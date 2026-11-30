<?php

declare(strict_types=1);

use CustomerSuite\BusinessError;
use CustomerSuite\Access;
use CustomerSuite\BatchJobs;
use CustomerSuite\Database;
use CustomerSuite\DemoWorkspace;
use CustomerSuite\Identity;
use CustomerSuite\Input;
use CustomerSuite\Migrations;
use CustomerSuite\Outreach;
use CustomerSuite\RenewalFollowups;
use CustomerSuite\Renewals;
use CustomerSuite\ServiceTickets;

require dirname(__DIR__) . '/src/bootstrap.php';

$command = $argv[1] ?? 'help';
if ($command === 'help') {
    echo "Customer Suite\n  migrate\n  health\n  init-admin <邮箱> <姓名>\n  sla-sweep <公司编号> <经理编号>\n";
    echo "  renewal-scan <公司编号> <经理编号> [窗口天数]\n  outreach-due <公司编号> <经理编号>\n";
    echo "  followup-scan <公司编号> <经理编号> [上一页游标]\n  followup-due <公司编号> <经理编号>\n";
    echo "  batch-run <公司编号> <经理编号> [条目数] [任务编号]\n";
    echo "  demo-subscriptions <演示库管理员邮箱>\n";
    echo "  demo-install <演示库管理员邮箱>\n";
    echo "  subscription-preflight <公司编号>\n  subscription-backfill <公司编号> <经理编号> [批量大小]\n";
    echo "  subscription-pilot <公司编号> <经理编号> <当前版本> <active|draining>\n";
    echo "初始化管理员前，通过环境变量 CRM_ADMIN_PASSWORD 提供密码。\n";
    echo "导入演示前，通过环境变量 CRM_DEMO_PASSWORD 提供演示岗位密码。\n";
    exit(0);
}

try {
    $db = Database::connect();
    $migrations = new Migrations($db, dirname(__DIR__) . '/database/migrations');
    $result = match ($command) {
        'migrate' => ['applied' => $migrations->migrate()],
        'health' => ['status' => $migrations->ready() ? 'ready' : 'migration_required'],
        'subscription-preflight' => (new CustomerSuite\SubscriptionPilot($db))->preflight(Input::id($argv[2] ?? null)),
        'subscription-backfill' => (new CustomerSuite\SubscriptionPilot($db))->backfill(new Access($db,Input::id($argv[3] ?? null)),
            Input::id($argv[2] ?? null),Input::integer($argv[4] ?? 100,'批量大小',1,500)),
        'subscription-pilot' => (new CustomerSuite\SubscriptionPilot($db))->change(new Access($db,Input::id($argv[3] ?? null)),
            Input::id($argv[2] ?? null),Input::integer($argv[4] ?? null,'当前版本',0,PHP_INT_MAX),$argv[5] ?? ''),
        'init-admin' => [
            'user_id' => (new Identity($db))->bootstrap($argv[3] ?? '', $argv[2] ?? '', (string) getenv('CRM_ADMIN_PASSWORD')),
        ],
        'demo-subscriptions' => (new DemoWorkspace($db))->subscriptions($argv[2] ?? ''),
        'demo-install' => (new DemoWorkspace($db))->install($argv[2] ?? '', (string) getenv('CRM_DEMO_PASSWORD')),
        'sla-sweep' => (new ServiceTickets($db))->sweep(new Access($db, Input::id($argv[3] ?? null, '经理编号')),
            Input::id($argv[2] ?? null, '公司编号')),
        'renewal-scan' => (new Renewals($db))->scan(new Access($db, Input::id($argv[3] ?? null, '经理编号')),
            Input::id($argv[2] ?? null, '公司编号'), ['window_days' => $argv[4] ?? 30]),
        'outreach-due' => (new Outreach($db))->processDue(new Access($db, Input::id($argv[3] ?? null, '经理编号')),
            Input::id($argv[2] ?? null, '公司编号')),
        'followup-scan' => (new RenewalFollowups($db))->scan(new Access($db, Input::id($argv[3] ?? null, '经理编号')),
            Input::id($argv[2] ?? null, '公司编号'), isset($argv[4]) ? Input::id($argv[4], '上一页游标') : 0, RenewalFollowups::clock()),
        'followup-due' => (new RenewalFollowups($db))->advance(new Access($db, Input::id($argv[3] ?? null, '经理编号')),
            Input::id($argv[2] ?? null, '公司编号')),
        'batch-run' => (new BatchJobs($db))->run(new Access($db, Input::id($argv[3] ?? null, '经理编号')),
            Input::id($argv[2] ?? null, '公司编号'), Input::integer($argv[4] ?? 20, '条目数', 1, 50),
            isset($argv[5]) ? Input::id($argv[5], '任务编号') : null),
        default => throw new BusinessError('未知命令，请运行 php bin/crm.php help。'),
    };
    echo Input::json($result), PHP_EOL;
    exit(($result['status'] ?? 'ready') === 'ready' ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
