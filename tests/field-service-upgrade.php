<?php

declare(strict_types=1);

use CustomerSuite\Access;
use CustomerSuite\Accounts;
use CustomerSuite\Database;
use CustomerSuite\Identity;
use CustomerSuite\Input;
use CustomerSuite\Operations;

// From the V4 archive or upgraded checkout as cwd. Only disposable schemas are accepted.
require getcwd().'/tests/bootstrap.php';
require getcwd().'/tests/SubscriptionFixture.php';
if ($argv[1]==='seed') {
    $identity=new Identity($db);
    $password=bin2hex(random_bytes(24));
    $admin=new Access($db,$identity->bootstrap('旧库管理员','upgrade-admin@example.test',$password));
    $company=$identity->addCompany($admin,'UPGRADE','迁移样例');
    $id=$identity->addUser($admin,'历史财务','finance@example.test',$password);
    $identity->membership($admin,$company,$id,'finance',true);
    $db->run("SET timestamp=UNIX_TIMESTAMP('2027-03-01 00:00:00')");
    $account=(new Accounts($db))->create($admin,$company,['name'=>'历史客户'])['id'];
    $data=signedSubscriptionPlanFixture($db,$admin,$company,$account,'upgrade',10,'CNY','v4','100.00');
    $ops=new Operations($db);
    $write=fn($action,$data)=>$ops->execute($admin,$company,$action,bin2hex(random_bytes(12)),$data)['result'];
    $write('pilot.backfill',['limit'=>10]);
    $write('pilot.change',['version'=>0,'state'=>'active']);
    $sub=$write('subscription.open',$data+['service_company_id'=>$company,'service_account_id'=>$account])['subscription_id'];
    $bill=$write('billing.draft',['id'=>$sub,'period'=>'2027-03']);
    same(10000,$bill['total_minor'],'Historical native bill has 100 CNY pending approval.');
} elseif ($argv[1]==='facts') {
    $tables=['accounts'=>'id,company_id,name','agreements'=>'id,company_id,active_revision,account_id',
        'users'=>'id,email,is_admin,active,auth_version','memberships'=>'company_id,user_id,role',
        'subscriptions'=>'id,company_id,agreement_id,plan_id,paid_from,version',
        'subscription_statements'=>'id,company_id,subscription_id,billing_period,state,total_minor,revision,digest',
        'subscription_statement_lines'=>'id,company_id,statement_id,origin_key,kind,amount_minor,quantity'];
    $facts=[];
    foreach ($tables as $table=>$columns) {
        $rows=$db->rows("SELECT $columns FROM $table ORDER BY $columns");
        if (!$rows) {throw new RuntimeException("Expected populated $table");}
        $facts[$table]=['rows'=>count($rows),'sha256'=>Input::digest($rows)];
    }
    echo Input::json($facts),PHP_EOL;
} elseif ($argv[1]==='resume') {
    $s=$db->row("SELECT * FROM subscription_statements WHERE state='draft'");
    $finance=$db->row("SELECT user_id FROM memberships WHERE company_id=? AND role='finance'",[$s['company_id']]);
    $actor=new Access($db,$finance['user_id']);
    $receipt=(new Operations($db))->execute($actor,$s['company_id'],'billing.lock','resume-v4-bill',
        ['id'=>$s['id'],'version'=>$s['revision'],'digest'=>$s['digest']])['result'];
    same(['locked',10000,$s['id']],[$receipt['state'],$receipt['total_minor'],$receipt['statement_id']],'Old finance identity completes the original draft in V5.');
    echo 'Historical finance permission, statement, amount and resumed approval verified.',PHP_EOL;
}
