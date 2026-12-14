<?php

require_once 'tests/units/Base.php';
use KanboardTests\units\Base;

use Kanboard\Core\Plugin\Loader;
use Kanboard\Core\Security\Role;
use Kanboard\Model\ProjectModel;
use Kanboard\Model\ProjectUserRoleModel;
use Kanboard\Model\SubtaskModel;
use Kanboard\Model\TaskCreationModel;
use Kanboard\Model\TaskFinderModel;
use Kanboard\Model\TaskModel;
use Kanboard\Model\TaskStatusModel;
use Kanboard\Model\UserModel;
use Kanboard\Model\UserNotificationFilterModel;

/**
 * Kanboard 1.2.59 changed four behaviours of the services this plugin replaces:
 * - TaskFinderModel::getProjectToken(): public task links only for open tasks of the project being rendered;
 * - TaskProjectMoveModel::moveToProject(): the task goes after the last task of the destination column and swimlane;
 * - TaskRecurrenceModel: monthly and yearly recurrences stay within the target month;
 * - UserNotificationFilterModel: the "assignee" filters also cover the user's subtasks.
 * The plugin's models must behave like core here.
 */
class Kanboard1259ParityTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        $plugin = new Loader($this->container);
        $plugin->scan();
    }

    public function testGetProjectTokenIsLimitedToOpenTasksOfTheProject()
    {
        $projectModel = new ProjectModel($this->container);
        $taskCreationModel = new TaskCreationModel($this->container);
        $taskStatusModel = new TaskStatusModel($this->container);
        $plugin = $this->container['taskFinderModel'];

        $this->assertEquals(1, $projectModel->create(array('name' => 'P1')));
        $this->assertEquals(2, $projectModel->create(array('name' => 'P2')));
        $this->assertTrue($projectModel->enablePublicAccess(1));
        $this->assertTrue($projectModel->enablePublicAccess(2));
        $this->assertEquals(1, $taskCreationModel->create(array('title' => 'Open in P1', 'project_id' => 1)));
        $this->assertEquals(2, $taskCreationModel->create(array('title' => 'Open in P2', 'project_id' => 2)));
        $this->assertEquals(3, $taskCreationModel->create(array('title' => 'Closed in P1', 'project_id' => 1)));
        $this->assertTrue($taskStatusModel->close(3));

        $p1 = $projectModel->getById(1);
        $p2 = $projectModel->getById(2);

        // Text of project 1: only its own open task gets the token
        $this->assertEquals($p1['token'], $plugin->getProjectToken(1, 1));
        $this->assertEmpty($plugin->getProjectToken(2, 1));
        $this->assertEmpty($plugin->getProjectToken(3, 1));
        $this->assertEmpty($plugin->getProjectToken(1, 0));

        // Older Kanboard versions call it without a project: unchanged behaviour
        $this->assertEquals($p2['token'], $plugin->getProjectToken(2));

        // Kanboard 1.2.59+: same result as core
        $core = new TaskFinderModel($this->container);
        $method = new ReflectionMethod($core, 'getProjectToken');
        if ($method->getNumberOfParameters() === 2) {
            foreach (array(array(1, 1), array(2, 1), array(3, 1), array(1, 0)) as $args) {
                $this->assertEquals($core->getProjectToken($args[0], $args[1]), $plugin->getProjectToken($args[0], $args[1]));
            }
        }
    }

    public function testMoveToProjectPutsTheTaskAfterTheLastTask()
    {
        $projectModel = new ProjectModel($this->container);
        $taskCreationModel = new TaskCreationModel($this->container);
        $taskFinderModel = new TaskFinderModel($this->container);

        $this->assertEquals(1, $projectModel->create(array('name' => 'Source')));
        $this->assertEquals(2, $projectModel->create(array('name' => 'Destination')));

        // Destination column 1 with a gap: positions 1 and 3 remain after the move of position 2
        $this->assertEquals(1, $taskCreationModel->create(array('title' => 'D1', 'project_id' => 2, 'column_id' => 5)));
        $this->assertEquals(2, $taskCreationModel->create(array('title' => 'D2', 'project_id' => 2, 'column_id' => 5)));
        $this->assertEquals(3, $taskCreationModel->create(array('title' => 'D3', 'project_id' => 2, 'column_id' => 5)));
        $this->assertTrue($this->container['taskProjectMoveModel']->moveToProject(2, 1));

        $this->assertEquals(4, $taskCreationModel->create(array('title' => 'Moved', 'project_id' => 1, 'column_id' => 1)));
        $this->assertTrue($this->container['taskProjectMoveModel']->moveToProject(4, 2, null, 5));

        $moved = $taskFinderModel->getById(4);
        $this->assertEquals(2, $moved['project_id']);
        $this->assertEquals(5, $moved['column_id']);
        $this->assertEquals(4, $moved['position'], 'after the highest position (3), not the task count + 1 (3)');
    }

    public function testMonthlyAndYearlyRecurrenceStayWithinTheTargetMonth()
    {
        $model = $this->container['taskRecurrenceModel'];

        $cases = array(
            array('2027-01-31', TaskModel::RECURRING_TIMEFRAME_MONTHS, 1, '2027-02-28'),
            array('2028-01-31', TaskModel::RECURRING_TIMEFRAME_MONTHS, 1, '2028-02-29'),
            array('2027-03-31', TaskModel::RECURRING_TIMEFRAME_MONTHS, -1, '2027-02-28'),
            array('2027-08-31', TaskModel::RECURRING_TIMEFRAME_MONTHS, 3, '2027-11-30'),
            array('2028-02-29', TaskModel::RECURRING_TIMEFRAME_YEARS, 1, '2029-02-28'),
            array('2027-01-15', TaskModel::RECURRING_TIMEFRAME_MONTHS, 1, '2027-02-15'),
            array('2027-01-31', TaskModel::RECURRING_TIMEFRAME_DAYS, 1, '2027-02-01'),
            array('2027-03-01', TaskModel::RECURRING_TIMEFRAME_DAYS, -1, '2027-02-28'),
        );

        foreach ($cases as $case) {
            list($start, $timeframe, $factor, $expected) = $case;
            $values = array(
                'date_due' => strtotime($start.' 10:00:00'),
                'recurrence_factor' => $factor,
                'recurrence_timeframe' => $timeframe,
                'recurrence_basedate' => TaskModel::RECURRING_BASEDATE_DUEDATE,
            );

            $model->calculateRecurringTaskDueDate($values);
            $this->assertEquals($expected.' 10:00:00', date('Y-m-d H:i:s', $values['date_due']), $start.' '.$timeframe.' '.$factor);
        }
    }

    public function testAssigneeFiltersCoverTheUsersSubtasks()
    {
        $projectModel = new ProjectModel($this->container);
        $userModel = new UserModel($this->container);
        $projectUserRoleModel = new ProjectUserRoleModel($this->container);
        $taskCreationModel = new TaskCreationModel($this->container);
        $subtaskModel = new SubtaskModel($this->container);
        $filter = $this->container['userNotificationFilterModel'];

        $this->assertEquals(2, $userModel->create(array('username' => 'subtask_owner')));
        $this->assertEquals(1, $projectModel->create(array('name' => 'P1')));
        $this->assertTrue($projectUserRoleModel->addUser(1, 2, Role::PROJECT_MEMBER));
        $this->assertEquals(1, $taskCreationModel->create(array('title' => 'T1', 'project_id' => 1, 'owner_id' => 1, 'creator_id' => 1)));
        $this->assertEquals(1, $subtaskModel->create(array('title' => 'S1', 'task_id' => 1, 'user_id' => 2)));

        $task = $this->container['taskFinderModel']->getDetails(1);
        $subtaskEvent = array('task' => $task, 'subtask' => $subtaskModel->getById(1));
        $taskEvent = array('task' => $task);

        foreach (array(UserNotificationFilterModel::FILTER_ASSIGNEE, UserNotificationFilterModel::FILTER_BOTH) as $mode) {
            $user = array('id' => 2, 'notifications_filter' => $mode);
            $this->assertTrue($filter->filterAssignee($user, $subtaskEvent) || $filter->filterBoth($user, $subtaskEvent), 'subtask event, filter '.$mode);
            $this->assertFalse($filter->filterAssignee($user, $taskEvent) || $filter->filterBoth($user, $taskEvent), 'task event, filter '.$mode);
        }

        // Someone else's subtask is not enough
        $other = array('id' => 3, 'notifications_filter' => UserNotificationFilterModel::FILTER_ASSIGNEE);
        $this->assertFalse($filter->filterAssignee($other, $subtaskEvent));
    }
}
