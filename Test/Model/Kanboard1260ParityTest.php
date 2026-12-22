<?php

require_once 'tests/units/Base.php';
use KanboardTests\units\Base;

use Kanboard\Core\Plugin\Loader;
use Kanboard\Model\ProjectModel;
use Kanboard\Model\TaskCreationModel;
use Kanboard\Model\TaskFinderModel;
use Kanboard\Model\TaskStatusModel;
use Kanboard\Plugin\Group_assign\Model\NewTaskFinderModel;
use Kanboard\Plugin\Group_assign\Model\OldTaskFinderModel;

/**
 * Kanboard 1.2.60 changed two things that reach the services this plugin replaces:
 * - ProjectRoleHelper::canReorderColumn() calls TaskFinderModel::getOwnerIdsByColumnAndSwimlaneId()
 *   while the board is shown to a user with a custom project role;
 * - TaskProjectMoveModel::moveToProject() takes $reopen, false when the user may not open the task.
 */
class Kanboard1260ParityTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        $plugin = new Loader($this->container);
        $plugin->scan();
    }

    public function testGetOwnerIdsByColumnAndSwimlaneId()
    {
        $projectModel = new ProjectModel($this->container);
        $taskCreationModel = new TaskCreationModel($this->container);
        $taskStatusModel = new TaskStatusModel($this->container);

        $this->assertEquals(1, $projectModel->create(array('name' => 'P1')));
        $this->assertEquals(2, $projectModel->create(array('name' => 'P2')));
        $this->assertEquals(1, $taskCreationModel->create(array('title' => 'A', 'project_id' => 1, 'column_id' => 1, 'owner_id' => 1)));
        $this->assertEquals(2, $taskCreationModel->create(array('title' => 'B', 'project_id' => 1, 'column_id' => 1, 'owner_id' => 1)));
        $this->assertEquals(3, $taskCreationModel->create(array('title' => 'C', 'project_id' => 1, 'column_id' => 1)));
        $this->assertEquals(4, $taskCreationModel->create(array('title' => 'D', 'project_id' => 1, 'column_id' => 2, 'owner_id' => 1)));
        $this->assertEquals(5, $taskCreationModel->create(array('title' => 'E', 'project_id' => 2, 'owner_id' => 1)));
        $this->assertTrue($taskStatusModel->close(2));

        // Open and closed tasks, each owner once; other columns and projects are not counted
        $expected = array(0, 1);

        foreach (array(new NewTaskFinderModel($this->container), new OldTaskFinderModel($this->container), $this->container['taskFinderModel']) as $finder) {
            $ownerIds = array_map('intval', $finder->getOwnerIdsByColumnAndSwimlaneId(1, 1, 1));
            sort($ownerIds);
            $this->assertSame($expected, $ownerIds, get_class($finder));
            $this->assertSame(array(), $finder->getOwnerIdsByColumnAndSwimlaneId(1, 3, 1), get_class($finder));
        }

        if (method_exists(TaskFinderModel::class, 'getOwnerIdsByColumnAndSwimlaneId')) {
            $core = new TaskFinderModel($this->container);
            $coreIds = array_map('intval', $core->getOwnerIdsByColumnAndSwimlaneId(1, 1, 1));
            sort($coreIds);
            $this->assertSame($coreIds, $expected);
        }
    }

    public function testMoveToProjectKeepsClosedTaskClosedWhenAsked()
    {
        $projectModel = new ProjectModel($this->container);
        $taskCreationModel = new TaskCreationModel($this->container);
        $taskStatusModel = new TaskStatusModel($this->container);

        $this->assertEquals(1, $projectModel->create(array('name' => 'P1')));
        $this->assertEquals(2, $projectModel->create(array('name' => 'P2')));
        $this->assertEquals(1, $taskCreationModel->create(array('title' => 'Closed 1', 'project_id' => 1)));
        $this->assertEquals(2, $taskCreationModel->create(array('title' => 'Closed 2', 'project_id' => 1)));
        $this->assertTrue($taskStatusModel->close(1));
        $this->assertTrue($taskStatusModel->close(2));

        $model = $this->container['taskProjectMoveModel'];

        // Kanboard 1.2.60 passes false when the user may not open or close the task
        $this->assertTrue($model->moveToProject(1, 2, null, null, null, null, false));
        $task = $this->container['taskFinderModel']->getById(1);
        $this->assertEquals(2, $task['project_id']);
        $this->assertEquals(0, $task['is_active']);

        // Default, and older Kanboard versions that do not pass it: the task is opened, as before
        $this->assertTrue($model->moveToProject(2, 2));
        $task = $this->container['taskFinderModel']->getById(2);
        $this->assertEquals(2, $task['project_id']);
        $this->assertEquals(1, $task['is_active']);
    }
}
