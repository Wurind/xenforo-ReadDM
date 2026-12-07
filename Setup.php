<?php

namespace Wurind\ReadDM;

use XF\AddOn\AbstractSetup;
use XF\AddOn\StepRunnerInstallTrait;
use XF\AddOn\StepRunnerUpgradeTrait;
use XF\AddOn\StepRunnerUninstallTrait;
use XF\Db\Schema\Create;

class Setup extends AbstractSetup
{
    use StepRunnerInstallTrait;
    use StepRunnerUpgradeTrait;
    use StepRunnerUninstallTrait;

    public function installStep1(): void
    {
        $this->schemaManager()->createTable(
            'xf_wurind_readdm_log',
            function (Create $table)
            {
                $table->addColumn('log_id', 'int')->autoIncrement();
                $table->addColumn('admin_user_id', 'int');
                $table->addColumn('conversation_id', 'int')->setDefault(0);
                $table->addColumn('action', 'varchar', 50);
                $table->addColumn('log_date', 'int');
                $table->addPrimaryKey('log_id');
                $table->addKey('admin_user_id');
                $table->addKey('conversation_id');
                $table->addKey('log_date');
            }
        );
    }

    public function uninstallStep1(): void
    {
        $this->schemaManager()->dropTable('xf_wurind_readdm_log');
    }
}