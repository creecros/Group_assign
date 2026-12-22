<?php

require_once 'tests/units/Base.php';
use KanboardTests\units\Base;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\Loader;
use Kanboard\Core\Security\Role;
use Kanboard\Model\CategoryModel;
use Kanboard\Model\ProjectModel;
use Kanboard\Model\ProjectRoleModel;
use Kanboard\Model\ProjectRoleRestrictionModel;
use Kanboard\Model\ProjectUserRoleModel;
use Kanboard\Model\TaskCreationModel;
use Kanboard\Model\TaskModel;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\Group_assign\Controller\GroupAssignTaskModificationController;

/**
 * The plugin's task edit form posts to GroupAssignTaskModificationController instead of Kanboard's
 * TaskModificationController, so it must apply the same rules. These are the scenarios of Kanboard's own
 * TaskModificationControllerTest (1.2.60), plus assignToMe() and start().
 */
class GroupAssignTaskModificationControllerTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        $plugin = new Loader($this->container);
        $plugin->scan();
    }

    public function testSameProjectRoleAsKanboardTaskModification()
    {
        $map = $this->container['projectAccessMap'];

        foreach (array('edit', 'update', 'assignToMe', 'start') as $method) {
            $this->assertSame($map->getRoles('TaskModificationController', $method), $map->getRoles('GroupAssignTaskModificationController', $method), $method);
        }

        $this->assertNotContains(Role::PROJECT_VIEWER, $map->getRoles('GroupAssignTaskModificationController', 'update'));
    }

    public function testUpdateIgnoresFieldsOutsideTheForm()
    {
        $this->createProjects();
        $this->buildRequest(array(
            'title'             => 'Changed',
            'column_id'         => 6,
            'swimlane_id'       => 2,
            'position'          => 10,
            'is_active'         => 0,
            'creator_id'        => 3,
            'date_completed'    => 123,
            'project_id'        => 2,
            'external_provider' => 'web',
            'external_uri'      => 'http://example.invalid/',
        ), 'redirect');

        $controller = new GroupAssignTaskModificationController($this->container);
        $controller->update();

        $task = $this->container['taskFinderModel']->getById(1);
        $this->assertEquals('Changed', $task['title']);
        $this->assertEquals(1, $task['project_id']);
        $this->assertEquals(1, $task['column_id']);
        $this->assertEquals(1, $task['swimlane_id']);
        $this->assertEquals(1, $task['position']);
        $this->assertEquals(1, $task['is_active']);
        $this->assertEquals(0, $task['creator_id']);
        $this->assertEmpty($task['date_completed']);
        $this->assertEmpty($task['external_provider']);
        $this->assertEmpty($task['external_uri']);
    }

    public function testUpdateWithCategoryFromAnotherProject()
    {
        $this->createProjects();
        $this->buildRequest(array('title' => 'Changed', 'category_id' => 2), 'html');

        $controller = new GroupAssignTaskModificationController($this->container);
        $controller->update();

        $task = $this->container['taskFinderModel']->getById(1);
        $this->assertEquals('Task A1', $task['title']);
        $this->assertEquals(0, $task['category_id']);
    }

    public function testUpdateWithUnassignableOwner()
    {
        $this->createProjects();
        $this->buildRequest(array('title' => 'Changed', 'owner_id' => 3), 'html');

        $controller = new GroupAssignTaskModificationController($this->container);
        $controller->update();

        $task = $this->container['taskFinderModel']->getById(1);
        $this->assertEquals('Task A1', $task['title']);
        $this->assertEquals(0, $task['owner_id']);
    }

    public function testUpdateWithAssignableOwner()
    {
        $this->createProjects();
        $this->buildRequest(array('title' => 'Changed', 'owner_id' => 2), 'redirect');

        $controller = new GroupAssignTaskModificationController($this->container);
        $controller->update();

        $task = $this->container['taskFinderModel']->getById(1);
        $this->assertEquals(2, $task['owner_id']);
    }

    public function testUpdateWithTaskCreationRestriction()
    {
        $this->createProjects();
        $this->restrictForCustomRole(ProjectRoleRestrictionModel::RULE_TASK_CREATION);
        $this->buildRequest(array('title' => 'Changed'), 'redirect');

        $controller = new GroupAssignTaskModificationController($this->container);
        $controller->update();

        $this->assertEquals('Changed', $this->container['taskFinderModel']->getById(1)['title']);
    }

    public function testUpdateCannotEnableRecurrenceWithTaskCreationRestriction()
    {
        if (! method_exists(BaseController::class, 'checkRecurringTaskCreation')) {
            $this->markTestSkipped('Kanboard 1.2.60+ checks the first column when a recurrence is enabled');
        }

        $this->createProjects();
        $this->restrictForCustomRole(ProjectRoleRestrictionModel::RULE_TASK_CREATION);
        $this->buildRequest(array(
            'title'              => 'Changed',
            'recurrence_status'  => TaskModel::RECURRING_STATUS_PENDING,
            'recurrence_trigger' => TaskModel::RECURRING_TRIGGER_CLOSE,
        ), 'none');

        $controller = new GroupAssignTaskModificationController($this->container);

        try {
            $controller->update();
            $this->fail('A custom role without task creation must not be able to enable a recurrence');
        } catch (AccessForbiddenException $e) {
            $task = $this->container['taskFinderModel']->getById(1);
            $this->assertEquals('Task A1', $task['title']);
            $this->assertEquals(TaskModel::RECURRING_STATUS_NONE, $task['recurrence_status']);
        }
    }

    public function testAssignToMeAndStartRequireTheToken()
    {
        $this->createProjects();

        foreach (array('assignToMe', 'start') as $action) {
            $this->buildGetRequest(array('task_id' => 1), 'none');
            $controller = new GroupAssignTaskModificationController($this->container);

            try {
                $controller->$action();
                $this->fail($action.' must check the token of the link');
            } catch (AccessForbiddenException $e) {
                $task = $this->container['taskFinderModel']->getById(1);
                $this->assertEquals(0, $task['owner_id'], $action);
                $this->assertEmpty($task['date_started'], $action);
            }
        }
    }

    public function testAssignToMeAndStartWithTheToken()
    {
        $this->createProjects();

        $this->buildGetRequest(array('task_id' => 1, 'csrf_token' => $this->container['token']->getReusableCSRFToken()), 'redirect');
        $controller = new GroupAssignTaskModificationController($this->container);
        $controller->assignToMe();
        $this->assertEquals(2, $this->container['taskFinderModel']->getById(1)['owner_id']);

        $this->buildGetRequest(array('task_id' => 1, 'csrf_token' => $this->container['token']->getReusableCSRFToken()), 'redirect');
        $controller = new GroupAssignTaskModificationController($this->container);
        $controller->start();
        $this->assertNotEmpty($this->container['taskFinderModel']->getById(1)['date_started']);
    }

    public function testAssignToMeWithAssigneeRestriction()
    {
        $this->createProjects();
        $this->restrictForCustomRole(ProjectRoleRestrictionModel::RULE_TASK_CHANGE_ASSIGNEE);
        $this->buildGetRequest(array('task_id' => 1, 'csrf_token' => $this->container['token']->getReusableCSRFToken()), 'none');

        $controller = new GroupAssignTaskModificationController($this->container);

        try {
            $controller->assignToMe();
            $this->fail('A custom role that cannot change the assignee must not be able to assign the task to itself');
        } catch (AccessForbiddenException $e) {
            $this->assertEquals(0, $this->container['taskFinderModel']->getById(1)['owner_id']);
        }
    }

    private function buildRequest(array $values, $responseMethod)
    {
        $values['csrf_token'] = $this->container['token']->getCSRFToken();

        unset($this->container['request']); // Other plugins may have used the service already
        $this->container['request'] = new Request(
            $this->container,
            array('REQUEST_METHOD' => 'POST'),
            array('task_id' => 1),
            $values
        );

        $this->mockResponse($responseMethod);
    }

    private function buildGetRequest(array $query, $responseMethod)
    {
        unset($this->container['request']); // Other plugins may have used the service already
        $this->container['request'] = new Request(
            $this->container,
            array('REQUEST_METHOD' => 'GET'),
            $query
        );

        $this->mockResponse($responseMethod);
    }

    private function mockResponse($responseMethod)
    {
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
        $categoryModel = new CategoryModel($this->container);
        $taskCreationModel = new TaskCreationModel($this->container);
        $userModel = new UserModel($this->container);

        $this->assertEquals(2, $userModel->create(array('username' => 'member')));
        $this->assertEquals(3, $userModel->create(array('username' => 'outsider')));

        $this->assertEquals(1, $projectModel->create(array('name' => 'Project A')));
        $this->assertEquals(2, $projectModel->create(array('name' => 'Project B')));
        $this->assertTrue($projectUserRoleModel->addUser(1, 2, Role::PROJECT_MEMBER));

        $this->assertEquals(1, $categoryModel->create(array('project_id' => 1, 'name' => 'Category A')));
        $this->assertEquals(2, $categoryModel->create(array('project_id' => 2, 'name' => 'Category B')));

        $this->assertEquals(1, $taskCreationModel->create(array('project_id' => 1, 'title' => 'Task A1')));

        $_SESSION['user'] = array(
            'id' => 2,
            'role' => Role::APP_USER,
            'username' => 'member',
        );
    }

    private function restrictForCustomRole($rule)
    {
        $projectRoleModel = new ProjectRoleModel($this->container);
        $projectUserRoleModel = new ProjectUserRoleModel($this->container);
        $projectRoleRestrictionModel = new ProjectRoleRestrictionModel($this->container);

        $this->assertEquals(1, $projectRoleModel->create(1, 'Restricted'));
        $this->assertTrue($projectUserRoleModel->changeUserRole(1, 2, 'Restricted'));
        $this->assertEquals(1, $projectRoleRestrictionModel->create(1, 1, $rule));
    }
}
