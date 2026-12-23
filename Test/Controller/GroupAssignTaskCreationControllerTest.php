<?php

require_once 'tests/units/Base.php';
use KanboardTests\units\Base;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\Loader;
use Kanboard\Core\Security\Role;
use Kanboard\Core\Template;
use Kanboard\Model\ColumnRestrictionModel;
use Kanboard\Model\GroupMemberModel;
use Kanboard\Model\GroupModel;
use Kanboard\Model\ProjectGroupRoleModel;
use Kanboard\Model\ProjectModel;
use Kanboard\Model\ProjectRoleModel;
use Kanboard\Model\ProjectRoleRestrictionModel;
use Kanboard\Model\ProjectUserRoleModel;
use Kanboard\Model\TaskCreationModel;
use Kanboard\Model\TaskModel;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\Group_assign\Controller\GroupAssignTaskCreationController;

/**
 * The plugin's task creation form posts to GroupAssignTaskCreationController instead of Kanboard's
 * TaskCreationController, so it must apply the same rules. These are the scenarios of Kanboard's own
 * TaskCreationControllerTest (1.2.60), plus the plugin's own fields.
 */
class GroupAssignTaskCreationControllerTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        $plugin = new Loader($this->container);
        $plugin->scan();
    }

    public function testSameProjectRoleAsKanboardTaskCreation()
    {
        $map = $this->container['projectAccessMap'];

        foreach (array('show', 'save', 'duplicateProjects') as $method) {
            $this->assertSame($map->getRoles('TaskCreationController', $method), $map->getRoles('GroupAssignTaskCreationController', $method), $method);
        }

        $this->assertNotContains(Role::PROJECT_VIEWER, $map->getRoles('GroupAssignTaskCreationController', 'save'));
    }

    public function testSaveIgnoresFieldsOutsideTheForm()
    {
        $this->createProjects();
        $this->buildRequest(array(
            'title'             => 'New task',
            'column_id'         => 1,
            'swimlane_id'       => 1,
            'project_id'        => 2,
            'creator_id'        => 3,
            'is_active'         => 0,
            'date_completed'    => 123,
            'external_provider' => 'web',
            'external_uri'      => 'http://example.invalid/',
        ), 'redirect');

        $controller = new GroupAssignTaskCreationController($this->container);
        $controller->save();

        $task = $this->container['taskFinderModel']->getById(2);
        $this->assertEquals('New task', $task['title']);
        $this->assertEquals(1, $task['project_id']);
        $this->assertEquals(2, $task['creator_id']);
        $this->assertEquals(1, $task['is_active']);
        $this->assertEmpty($task['date_completed']);
        $this->assertEmpty($task['external_provider']);
        $this->assertEmpty($task['external_uri']);
    }

    public function testSaveWithColumnFromAnotherProject()
    {
        $this->createProjects();
        $this->buildRequest(array('title' => 'New task', 'column_id' => 6, 'swimlane_id' => 2), 'redirect');

        $controller = new GroupAssignTaskCreationController($this->container);
        $controller->save();

        $this->assertEquals(1, $this->container['taskFinderModel']->countByProjectId(1));
        $this->assertEmpty($this->container['taskFinderModel']->getById(2));
    }

    public function testSaveWithUnassignableOwner()
    {
        $this->createProjects();
        $this->buildRequest(array('title' => 'New task', 'column_id' => 1, 'swimlane_id' => 1, 'owner_id' => 3), 'html');

        $controller = new GroupAssignTaskCreationController($this->container);
        $controller->save();

        $this->assertEmpty($this->container['taskFinderModel']->getById(2));
    }

    public function testSaveWithAssigneeGroupAndOtherAssignees()
    {
        $this->createProjects();
        $this->addGroupToProject();
        $this->buildRequest(array('title' => 'New task', 'column_id' => 1, 'swimlane_id' => 1, 'owner_id' => 2, 'owner_gp' => 1, 'owner_ms' => array(4)), 'redirect');

        $controller = new GroupAssignTaskCreationController($this->container);
        $controller->save();

        $task = $this->container['taskFinderModel']->getById(2);
        $this->assertEquals(2, $task['owner_id']);
        $this->assertEquals(1, $task['owner_gp']);
        $this->assertGreaterThan(0, $task['owner_ms']);
        $this->assertEquals(array(4), array_map('intval', array_column($this->container['multiselectMemberModel']->getMembers($task['owner_ms']), 'id')));
    }

    public function testSaveIgnoresAllAssigneesWithAssigneeRestriction()
    {
        $this->createProjects();
        $this->addGroupToProject();
        $this->restrictAssigneeForCustomRole();
        $this->buildRequest(array('title' => 'New task', 'column_id' => 1, 'swimlane_id' => 1, 'owner_id' => 2, 'owner_gp' => 1, 'owner_ms' => array(4)), 'redirect');

        $controller = new GroupAssignTaskCreationController($this->container);
        $controller->save();

        $task = $this->container['taskFinderModel']->getById(2);
        $this->assertEquals('New task', $task['title']);
        $this->assertEquals(0, $task['owner_id']);
        $this->assertEquals(0, $task['owner_gp']);
        $this->assertEquals(0, $task['owner_ms']);
    }

    public function testSaveAnotherTaskWithAssigneeRestriction()
    {
        $this->createProjects();
        $this->restrictAssigneeForCustomRole();
        $this->buildRequest(array('title' => 'New task', 'column_id' => 1, 'swimlane_id' => 1, 'color_id' => 'blue', 'another_task' => 1), 'html');
        $params = $this->captureTemplateParams();

        $controller = new GroupAssignTaskCreationController($this->container);
        $controller->save();

        $this->assertEquals(0, $this->container['taskFinderModel']->getById(2)['owner_id']);
        $this->assertSame(0, $params['task_creation/show']['values']['owner_id']);
    }

    public function testSaveWithoutColumnWhenFirstColumnIsBlockedForCustomRole()
    {
        if (! method_exists(BaseController::class, 'checkRecurringTaskCreation')) {
            $this->markTestSkipped('Kanboard 1.2.60+ checks the first column when the form has no column (same release as the recurrence check)');
        }

        $this->createProjects();
        $this->blockFirstColumnForCustomRole();
        $this->buildRequest(array('title' => 'New task', 'swimlane_id' => 1), 'redirect');

        $controller = new GroupAssignTaskCreationController($this->container);
        $controller->save();

        $this->assertEmpty($this->container['taskFinderModel']->getById(2));
    }

    public function testSaveWithAllowedColumnWhenFirstColumnIsBlockedForCustomRole()
    {
        $this->createProjects();
        $this->blockFirstColumnForCustomRole();
        $this->buildRequest(array('title' => 'New task', 'column_id' => 2, 'swimlane_id' => 1), 'redirect');

        $controller = new GroupAssignTaskCreationController($this->container);
        $controller->save();

        $task = $this->container['taskFinderModel']->getById(2);
        $this->assertEquals('New task', $task['title']);
        $this->assertEquals(2, $task['column_id']);
    }

    public function testSaveRecurringTaskWithAllowedColumnWhenFirstColumnIsBlockedForCustomRole()
    {
        if (! method_exists(BaseController::class, 'checkRecurringTaskCreation')) {
            $this->markTestSkipped('Kanboard 1.2.60+ checks the first column when a recurrence is enabled');
        }

        $this->createProjects();
        $this->blockFirstColumnForCustomRole();
        $this->buildRequest(array(
            'title'              => 'New task',
            'column_id'          => 2,
            'swimlane_id'        => 1,
            'recurrence_status'  => TaskModel::RECURRING_STATUS_PENDING,
            'recurrence_trigger' => TaskModel::RECURRING_TRIGGER_CLOSE,
        ), 'none');

        $controller = new GroupAssignTaskCreationController($this->container);

        try {
            $controller->save();
            $this->fail('Recurring tasks are created in the first column, so its restrictions must be applied');
        } catch (AccessForbiddenException $e) {
            $this->assertEmpty($this->container['taskFinderModel']->getById(2));
        }
    }

    public function testDuplicateProjectsToProjectsWhereUserIsMember()
    {
        $this->createProjects();
        $this->assertTrue($this->container['projectUserRoleModel']->addUser(2, 2, Role::PROJECT_MEMBER));
        $this->buildRequest(array('task_id' => 1, 'project_ids' => array(2)), 'redirect');

        $controller = new GroupAssignTaskCreationController($this->container);
        $controller->duplicateProjects();

        $this->assertEquals(1, $this->container['taskFinderModel']->countByProjectId(2));
    }

    public function testDuplicateProjectsWithProjectWhereUserIsViewer()
    {
        $this->createProjects();
        $this->assertEquals(3, $this->container['projectModel']->create(array('name' => 'Project C')));
        $this->assertTrue($this->container['projectUserRoleModel']->addUser(2, 2, Role::PROJECT_MEMBER));
        $this->assertTrue($this->container['projectUserRoleModel']->addUser(3, 2, Role::PROJECT_VIEWER));
        $this->buildRequest(array('task_id' => 1, 'project_ids' => array(2, 3)), 'none');

        $controller = new GroupAssignTaskCreationController($this->container);

        try {
            $controller->duplicateProjects();
            $this->fail('A project viewer must not be able to duplicate a task into the project');
        } catch (AccessForbiddenException $e) {
            // The allowed destination must not receive a copy either
            $this->assertEquals(0, $this->container['taskFinderModel']->countByProjectId(2));
            $this->assertEquals(0, $this->container['taskFinderModel']->countByProjectId(3));
        }
    }

    public function testDuplicateProjectsWithTaskOfAnotherProject()
    {
        $this->createProjects();
        $this->assertTrue($this->container['projectUserRoleModel']->addUser(2, 2, Role::PROJECT_MEMBER));
        $taskCreationModel = new TaskCreationModel($this->container);
        $this->assertEquals(2, $taskCreationModel->create(array('project_id' => 2, 'title' => 'Task B1')));
        $this->assertEquals(3, $this->container['projectModel']->create(array('name' => 'Project C')));
        $this->assertTrue($this->container['projectUserRoleModel']->addUser(3, 2, Role::PROJECT_MEMBER));

        // The URL names project A, the task belongs to project B
        $this->buildRequest(array('task_id' => 2, 'project_ids' => array(3)), 'none');

        $controller = new GroupAssignTaskCreationController($this->container);

        try {
            $controller->duplicateProjects();
            $this->fail('A task of another project must not be duplicated through this project');
        } catch (AccessForbiddenException $e) {
            $this->assertEquals(0, $this->container['taskFinderModel']->countByProjectId(3));
        }
    }

    public function testDuplicateProjectsWithRecurringTaskWhenFirstColumnIsBlocked()
    {
        if (! method_exists(BaseController::class, 'canCreateRecurringTask')) {
            $this->markTestSkipped('Kanboard after 1.2.60 checks the first column when a recurring task is copied');
        }

        $this->createProjects();
        $projectRoleModel = new ProjectRoleModel($this->container);
        $projectUserRoleModel = new ProjectUserRoleModel($this->container);
        $columnRestrictionModel = new ColumnRestrictionModel($this->container);
        $taskCreationModel = new TaskCreationModel($this->container);

        $this->assertEquals(1, $projectRoleModel->create(2, 'Creator'));
        $this->assertTrue($projectUserRoleModel->addUser(2, 2, 'Creator'));
        $this->assertEquals(1, $columnRestrictionModel->create(2, 1, 5, ColumnRestrictionModel::RULE_BLOCK_TASK_CREATION));
        $this->assertEquals(2, $taskCreationModel->create(array(
            'project_id'         => 1,
            'column_id'          => 2,
            'title'              => 'Recurring task',
            'recurrence_status'  => TaskModel::RECURRING_STATUS_PENDING,
            'recurrence_trigger' => TaskModel::RECURRING_TRIGGER_CLOSE,
        )));
        $this->buildRequest(array('task_id' => 2, 'project_ids' => array(2)), 'none');

        $controller = new GroupAssignTaskCreationController($this->container);

        try {
            $controller->duplicateProjects();
            $this->fail('Recurring tasks are created in the first column, so its restrictions must be applied');
        } catch (AccessForbiddenException $e) {
            $this->assertEquals(0, $this->container['taskFinderModel']->countByProjectId(2));
        }
    }

    public function testDuplicateProjectsListExcludesProjectsWhereUserIsViewer()
    {
        $this->createProjects();
        $this->assertEquals(3, $this->container['projectModel']->create(array('name' => 'Project C')));
        $this->assertTrue($this->container['projectUserRoleModel']->addUser(2, 2, Role::PROJECT_MEMBER));
        $this->assertTrue($this->container['projectUserRoleModel']->addUser(3, 2, Role::PROJECT_VIEWER));
        $this->buildRequest(array(
            'title' => 'New task',
            'column_id' => 1,
            'swimlane_id' => 1,
            'duplicate_multiple_projects' => 1,
        ), 'html');

        $params = $this->captureTemplateParams();

        $controller = new GroupAssignTaskCreationController($this->container);
        $controller->save();

        $this->assertSame(array(2 => 'Project B'), $params['task_creation/duplicate_projects']['projects_list']);
    }

    private function captureTemplateParams()
    {
        $params = new \ArrayObject();

        unset($this->container['template']); // Other plugins may have used the service already
        $this->container['template'] = $this->createStub(Template::class);
        $this->container['template']
            ->method('render')
            ->willReturnCallback(function ($template, array $templateParams = array()) use ($params) {
                $params[$template] = $templateParams;
                return '';
            });

        return $params;
    }

    private function buildRequest(array $values, $responseMethod)
    {
        $values['csrf_token'] = $this->container['token']->getCSRFToken();

        unset($this->container['request']); // Other plugins may have used the service already
        $this->container['request'] = new Request(
            $this->container,
            array('REQUEST_METHOD' => 'POST'),
            array('project_id' => 1),
            $values
        );

        unset($this->container['response']); // Other plugins may have used the service already
        $this->container['response'] = $this->getMockBuilder(Response::class)
            ->setConstructorArgs(array($this->container))
            ->onlyMethods(array('redirect', 'html'))
            ->getMock();

        $this->container['response']
            ->expects($responseMethod === 'redirect' ? $this->once() : $this->never())
            ->method('redirect');

        $this->container['response']
            ->expects($responseMethod === 'html' ? $this->once() : $this->never())
            ->method('html');
    }

    private function createProjects()
    {
        $projectModel = new ProjectModel($this->container);
        $projectUserRoleModel = new ProjectUserRoleModel($this->container);
        $taskCreationModel = new TaskCreationModel($this->container);
        $userModel = new UserModel($this->container);

        $this->assertEquals(2, $userModel->create(array('username' => 'member')));
        $this->assertEquals(3, $userModel->create(array('username' => 'outsider')));
        $this->assertEquals(4, $userModel->create(array('username' => 'colleague')));

        $this->assertEquals(1, $projectModel->create(array('name' => 'Project A')));
        $this->assertEquals(2, $projectModel->create(array('name' => 'Project B')));
        $this->assertTrue($projectUserRoleModel->addUser(1, 2, Role::PROJECT_MEMBER));
        $this->assertTrue($projectUserRoleModel->addUser(1, 4, Role::PROJECT_MEMBER));

        $this->assertEquals(1, $taskCreationModel->create(array('project_id' => 1, 'title' => 'Task A1')));

        $_SESSION['user'] = array(
            'id' => 2,
            'role' => Role::APP_USER,
            'username' => 'member',
        );
    }

    private function addGroupToProject()
    {
        $groupModel = new GroupModel($this->container);
        $groupMemberModel = new GroupMemberModel($this->container);
        $projectGroupRoleModel = new ProjectGroupRoleModel($this->container);

        $this->assertEquals(1, $groupModel->create('Developers'));
        $this->assertTrue($groupMemberModel->addUser(1, 4));
        $this->assertTrue($projectGroupRoleModel->addGroup(1, 1, Role::PROJECT_MEMBER));
    }

    private function restrictAssigneeForCustomRole()
    {
        $projectRoleModel = new ProjectRoleModel($this->container);
        $projectUserRoleModel = new ProjectUserRoleModel($this->container);
        $projectRoleRestrictionModel = new ProjectRoleRestrictionModel($this->container);

        $this->assertEquals(1, $projectRoleModel->create(1, 'Restricted'));
        $this->assertTrue($projectUserRoleModel->changeUserRole(1, 2, 'Restricted'));
        $this->assertEquals(1, $projectRoleRestrictionModel->create(1, 1, ProjectRoleRestrictionModel::RULE_TASK_CHANGE_ASSIGNEE));
    }

    private function blockFirstColumnForCustomRole()
    {
        $projectRoleModel = new ProjectRoleModel($this->container);
        $projectUserRoleModel = new ProjectUserRoleModel($this->container);
        $columnRestrictionModel = new ColumnRestrictionModel($this->container);

        $this->assertEquals(1, $projectRoleModel->create(1, 'Creator'));
        $this->assertTrue($projectUserRoleModel->changeUserRole(1, 2, 'Creator'));
        $this->assertEquals(1, $columnRestrictionModel->create(1, 1, 1, ColumnRestrictionModel::RULE_BLOCK_TASK_CREATION));
    }
}
