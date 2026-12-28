<?php

require_once 'tests/units/Base.php';
use KanboardTests\units\Base;

use Kanboard\Action\TaskMoveAnotherProject;
use Kanboard\Core\Plugin\Loader;
use Kanboard\Core\Security\Role;
use Kanboard\Event\TaskEvent;
use Kanboard\Helper\ProjectRoleHelper;
use Kanboard\Model\TaskModel;

/**
 * Kanboard after 1.2.60 calls moveToProject(..., automatic: true) from the automatic action, and checks in
 * moveToProject() that a move does not give the user new rights over the task. This plugin replaces that model.
 */
class TaskProjectMovePermissionTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        $plugin = new Loader($this->container);
        $plugin->scan();

        $this->assertEquals(2, $this->container['userModel']->create(array('username' => 'member')));
        $this->assertEquals(1, $this->container['projectModel']->create(array('name' => 'Source'), 1, true));
        $this->assertEquals(2, $this->container['projectModel']->create(array('name' => 'Destination'), 1, true));
        $this->assertTrue($this->container['projectUserRoleModel']->addUser(1, 2, Role::PROJECT_MEMBER));
        $this->assertEquals(1, $this->container['groupModel']->create('Group A'));
        $this->assertTrue($this->container['projectGroupRoleModel']->addGroup(1, 1, Role::PROJECT_MEMBER));
        $this->assertEquals(1, $this->container['multiselectModel']->create());
        $this->assertTrue($this->container['multiselectMemberModel']->addUser(1, 2));
        $this->assertEquals(1, $this->container['taskCreationModel']->create(array(
            'project_id' => 1, 'title' => 'Task', 'creator_id' => 1, 'owner_gp' => 1, 'owner_ms' => 1, 'tags' => array('T1'),
        )));
    }

    public function testAutomaticActionMovesTheTaskWhateverTheRoleOfTheUser()
    {
        // The user may not remove the task in the source project, but could in the destination
        $this->assertTrue($this->container['projectUserRoleModel']->addUser(2, 2, Role::PROJECT_MANAGER));
        $_SESSION['user'] = $this->container['userModel']->getById(2);

        $action = new TaskMoveAnotherProject($this->container);
        $action->setProjectId(1);
        $action->setParam('project_id', 2);
        $action->setParam('column_id', 1);

        $event = new TaskEvent(array('task_id' => 1, 'task' => $this->container['taskFinderModel']->getById(1)));
        $this->assertTrue($action->execute($event, TaskModel::EVENT_CLOSE));
        $this->assertEquals(2, $this->container['taskFinderModel']->getProjectId(1));
    }

    public function testMoveThatGivesNewRightsIsRefusedAndChangesNothing()
    {
        if (! method_exists(ProjectRoleHelper::class, 'canTransferTask')) {
            $this->markTestSkipped('Kanboard after 1.2.60 checks the rights gained by a move');
        }

        $this->assertTrue($this->container['projectUserRoleModel']->addUser(2, 2, Role::PROJECT_MANAGER));
        $_SESSION['user'] = $this->container['userModel']->getById(2);
        $before = $this->container['taskFinderModel']->getById(1);

        $this->assertFalse($this->container['taskProjectMoveModel']->moveToProject(1, 2));

        $this->assertEquals($before, $this->container['taskFinderModel']->getById(1));
        $this->assertEquals(1, $before['owner_gp']);
        $this->assertEquals(1, $before['owner_ms']);
        $this->assertCount(1, $this->container['multiselectMemberModel']->getMembers(1));
        $tag = $this->container['tagModel']->getById(key($this->container['taskTagModel']->getList(1)));
        $this->assertEquals(1, $tag['project_id']);
    }

    public function testMoveWithTheSameRoleIsAllowed()
    {
        $this->assertTrue($this->container['projectUserRoleModel']->addUser(2, 2, Role::PROJECT_MEMBER));
        $_SESSION['user'] = $this->container['userModel']->getById(2);

        $this->assertTrue($this->container['taskProjectMoveModel']->moveToProject(1, 2));
        $this->assertEquals(2, $this->container['taskFinderModel']->getProjectId(1));
    }

    public function testMoveWithoutUserSessionIsAllowed()
    {
        // Command line and application API
        $this->assertTrue($this->container['taskProjectMoveModel']->moveToProject(1, 2));
        $this->assertEquals(2, $this->container['taskFinderModel']->getProjectId(1));
    }
}
