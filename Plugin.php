<?php

namespace Kanboard\Plugin\Group_assign;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Translator;
use Kanboard\Model\TaskModel;
use Kanboard\Model\ProjectGroupRoleModel;
use Kanboard\Plugin\Group_assign\Model\NewTaskFinderModel;
use Kanboard\Plugin\Group_assign\Model\NewUserNotificationFilterModel;
use Kanboard\Plugin\Group_assign\Model\MultiselectModel;
use Kanboard\Plugin\Group_assign\Model\MultiselectMemberModel;
use Kanboard\Plugin\Group_assign\Model\OldTaskFinderModel;
use Kanboard\Plugin\Group_assign\Helper\NewTaskHelper;
use Kanboard\Plugin\Group_assign\Filter\TaskAllAssigneeFilter;
use Kanboard\Plugin\Group_assign\Action\EmailGroup;
use Kanboard\Plugin\Group_assign\Action\EmailGroupDue;
use Kanboard\Plugin\Group_assign\Action\EmailOtherAssignees;
use Kanboard\Plugin\Group_assign\Action\EmailOtherAssigneesDue;
use Kanboard\Plugin\Group_assign\Action\AssignGroup;
use Kanboard\Plugin\Group_assign\Model\GroupAssignCalendarModel;
use Kanboard\Plugin\Group_assign\Model\GroupAssignTaskDuplicationModel;
use Kanboard\Plugin\Group_assign\Model\TaskProjectMoveModel;
use Kanboard\Plugin\Group_assign\Model\TaskRecurrenceModel;
use Kanboard\Plugin\Group_assign\Model\NewMetaMagikSubquery;
use Kanboard\Plugin\Group_assign\Model\OldMetaMagikSubquery;
use Kanboard\Plugin\Group_assign\Api\Procedure\GroupAssignTaskProcedures;
use PicoDb\Table;
use PicoDb\Database;
use Kanboard\Core\Security\Role;
use Kanboard\Model\TaskFinderModel;

class Plugin extends Base
{
    public function initialize()
    {
        //Events & Changes
        $this->template->setTemplateOverride('task/changes', 'group_assign:task/changes');

        //Notifications
        $this->container['userNotificationFilterModel'] = $this->container->factory(function ($c) {
            return new NewUserNotificationFilterModel($c);
        });

        //Helpers
        $this->helper->register('newTaskHelper', '\Kanboard\Plugin\Group_assign\Helper\NewTaskHelper');
        $this->helper->register('sizeAvatarHelperExtend', '\Kanboard\Plugin\Group_assign\Helper\SizeAvatarHelperExtend');

        //Models and backward compatibility
        $load_new_classes = true;
        $applications_version = str_replace('v', '', APP_VERSION);

        if (strpos(APP_VERSION, 'master') !== false || strpos(APP_VERSION, 'main') !== false) {
            if (file_exists('ChangeLog')) {
                $applications_version = trim(file_get_contents('ChangeLog', false, null, 8, 6), ' ');
                $clean_appversion = preg_replace('/\s+/', '', $applications_version);
                // Kanboard 1.2.6 and later get the current classes (since 5c1a2d3 this comparison was inverted)
                $load_new_classes = version_compare($clean_appversion, '1.2.6', '>=');
            }
        } else {
            $load_new_classes = version_compare($applications_version, '1.2.5', '>');
        }

        if ($load_new_classes) {
            if (file_exists('plugins/MetaMagik')) {
                $this->container['taskFinderModel'] = $this->container->factory(function ($c) {
                    return new NewMetaMagikSubquery($c);
                });
            } else {
                $this->container['taskFinderModel'] = $this->container->factory(function ($c) {
                    return new NewTaskFinderModel($c);
                });
            }
            $this->container['taskDuplicationModel'] = $this->container->factory(function ($c) {
                return new GroupAssignTaskDuplicationModel($c);
            });
            $this->container['taskProjectMoveModel'] = $this->container->factory(function ($c) {
                return new TaskProjectMoveModel($c);
            });
            $this->container['taskRecurrenceModel'] = $this->container->factory(function ($c) {
                return new TaskRecurrenceModel($c);
            });
        } else {
            if (file_exists('plugins/MetaMagik')) {
                $this->container['taskFinderModel'] = $this->container->factory(function ($c) {
                    return new OldMetaMagikSubquery($c);
                });
            } else {
                $this->container['taskFinderModel'] = $this->container->factory(function ($c) {
                    return new OldTaskFinderModel($c);
                });
            }
            $this->container['taskDuplicationModel'] = $this->container->factory(function ($c) {
                return new GroupAssignTaskDuplicationModel($c);
            });            
            $this->container['taskProjectMoveModel'] = $this->container->factory(function ($c) {
                return new TaskProjectMoveModel($c);
            });
            $this->container['taskRecurrenceModel'] = $this->container->factory(function ($c) {
                return new TaskRecurrenceModel($c);
            });
        }
        
        $this->hook->on('model:task:project_duplication:aftersave', function($hook_values) {
            $destination = $hook_values['destination_task_id'];
            $source = $hook_values['source_task_id'];
            $project_Id = $this->taskFinderModel->getProjectId($destination);

            if ($destination !== false) {
                // Check if the group is allowed for the destination project
                $group_id = $this->db->table(TaskModel::TABLE)->eq('id', $source)->findOneColumn('owner_gp');
                if ($group_id > 0) {
                    $group_in_project = $this->db
                        ->table(ProjectGroupRoleModel::TABLE)
                        ->eq('project_id', $project_Id)
                        ->eq('group_id', $group_id)
                        ->exists();
                    if ($group_in_project) {
                        $this->db->table(TaskModel::TABLE)->eq('id', $hook_values['destination_task_id'])->update(['owner_gp' => $group_id]);
                    }
                }
    
                // Check if the other assignees are allowed for the destination project
                $ms_id = $this->db->table(TaskModel::TABLE)->eq('id', $source)->findOneColumn('owner_ms');
                if ($ms_id > 0) {
                    $users_in_ms = $this->multiselectMemberModel->getMembers($ms_id);
                    $assignable_users = array();
                    foreach ($users_in_ms as $user) {
                        if ($this->projectPermissionModel->isAssignable($project_Id, $user['id'])) {
                            $assignable_users[] = (int) $user['id'];
                        }
                    }

                    $new_ms_id = $this->groupAssignmentModel->createMultiselect($assignable_users);
                    $this->db->table(TaskModel::TABLE)->eq('id', $hook_values['destination_task_id'])->update(['owner_ms' => $new_ms_id]);
                }
            }
        });

        //Task - Template - details.php
        $this->template->hook->attach('template:task:details:third-column', 'group_assign:task/details');
        $this->template->hook->attach('template:task:details:third-column', 'group_assign:task/multi');

        //Forms - task_creation.php and task_modification.php
        if (file_exists('plugins/TemplateTitle')) {
            $this->template->setTemplateOverride('task_creation/show', 'group_assign:task_creation/show_TT');
            $this->template->setTemplateOverride('task_modification/show', 'group_assign:task_modification/show_TT');
        } else {
            $this->template->setTemplateOverride('task_creation/show', 'group_assign:task_creation/show');
            $this->template->setTemplateOverride('task_modification/show', 'group_assign:task_modification/show');
        }
        //Board
        $this->template->hook->attach('template:board:private:task:before-title', 'group_assign:board/group');

        if ($this->configModel->get('boardcustomizer_compactlayout', '') == 'enable') {
            $this->template->hook->attach('template:board:private:task:before-avatar', 'group_assign:board/multi');
        } else {
            $this->template->hook->attach('template:board:private:task:before-title', 'group_assign:board/multi');
        }
        $groupmodel = $this->projectGroupRoleModel;
        $this->template->hook->attachCallable('template:app:filters-helper:after', 'group_assign:board/filter', function ($array = array()) use ($groupmodel) {
            if (!empty($array) && $array['id'] >= 1) {
                return ['grouplist' => array_column($groupmodel->getGroups($array['id']), 'name')];
            } else {
                return ['grouplist' => array()];
            }
        });

        //Filter
        $this->container->extend('taskLexer', function ($taskLexer, $c) {
            $taskLexer->withFilter(TaskAllAssigneeFilter::getInstance()->setDatabase($c['db'])
                                                                    ->setCurrentUserId($c['userSession']->getId()));
            return $taskLexer;
        });

        //Actions
        $this->actionManager->register(new EmailGroup($this->container));
        $this->actionManager->register(new EmailGroupDue($this->container));
        $this->actionManager->register(new EmailOtherAssignees($this->container));
        $this->actionManager->register(new EmailOtherAssigneesDue($this->container));
        $this->actionManager->register(new AssignGroup($this->container));

        //Params
        $this->template->setTemplateOverride('action_creation/params', 'group_assign:action_creation/params');

        //CSS
        $this->hook->on('template:layout:css', array('template' => 'plugins/Group_assign/Assets/css/group_assign.css'));

        //JS
        $this->hook->on('template:layout:js', array('template' => 'plugins/Group_assign/Assets/js/group_assign.js'));

        //Calendar Events
        $container = $this->container;

        $this->hook->on('controller:calendar:user:events', function ($user_id, $start, $end) use ($container) {
            $model = new GroupAssignCalendarModel($container);
            return $model->getUserCalendarEvents($user_id, $start, $end); // Return new events
        });

        //Roles
        $this->template->hook->attach('template:config:application', 'group_assign:config/toggle');

        // The task forms post to these controllers: same project role as Kanboard's own task controllers
        $this->projectAccessMap->add('GroupAssignTaskCreationController', '*', Role::PROJECT_MEMBER);
        $this->projectAccessMap->add('GroupAssignTaskModificationController', '*', Role::PROJECT_MEMBER);

        if ($this->configModel->get('enable_am_group_management', '2') == 1) {
            $this->applicationAccessMap->add('GroupListController', '*', Role::APP_MANAGER);
            $this->applicationAccessMap->add('GroupCreationController', '*', Role::APP_MANAGER);
            $this->template->setTemplateOverride('header/user_dropdown', 'group_assign:header/user_dropdown');
        }

        //API
        if ($this->container->offsetExists('api')) {
            if ($this->container->offsetExists('apiProjectAccessMap')) {
                $this->apiProjectAccessMap->add('GroupAssignTaskProcedures', 'createTaskGroupAssign', Role::PROJECT_MEMBER);
                $this->apiProjectAccessMap->add('GroupAssignTaskProcedures', 'updateTaskGroupAssign', Role::PROJECT_MEMBER);
                $this->apiProjectAccessMap->add('GroupAssignTaskProcedures', 'getTaskGroupAssign', Role::PROJECT_VIEWER);
                $this->apiProjectAccessMap->add('GroupAssignTaskProcedures', 'patchTaskGroupAssign', Role::PROJECT_MEMBER);
            }

            $procedure = new GroupAssignTaskProcedures($this->container);
            $this->api->getProcedureHandler()->withClassAndMethod('createTaskGroupAssign', $procedure, 'createTaskGroupAssign');
            $this->api->getProcedureHandler()->withClassAndMethod('updateTaskGroupAssign', $procedure, 'updateTaskGroupAssign');
            $this->api->getProcedureHandler()->withClassAndMethod('getTaskGroupAssign', $procedure, 'getTaskGroupAssign');
            $this->api->getProcedureHandler()->withClassAndMethod('patchTaskGroupAssign', $procedure, 'patchTaskGroupAssign');
        }
    }

    public function onStartup()
    {
        Translator::load($this->languageModel->getCurrentLanguage(), __DIR__.'/Locale');
    }

    public function getClasses()
    {
        return [
            'Plugin\Group_assign\Model' => [
                'MultiselectMemberModel', 'MultiselectModel', 'GroupAssignmentModel', 'GroupColorExtension', 'TaskProjectMoveModel', 'TaskRecurrenceModel',
            ],
        ];
    }

    public function getPluginName()
    {
        return 'Group_assign';
    }
    public function getPluginDescription()
    {
        return t('Add group assignment to tasks');
    }
    public function getPluginAuthor()
    {
        return 'Craig Crosby';
    }
    public function getPluginVersion()
    {
        return '1.8.5';
    }
    public function getPluginHomepage()
    {
        return 'https://github.com/creecros/group_assign';
    }
}
