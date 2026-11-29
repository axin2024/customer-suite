<?php

declare(strict_types=1);

use CustomerSuite\Access;
use CustomerSuite\Contacts;
use CustomerSuite\Operations;
use CustomerSuite\SubscriptionRenewals;
use CustomerSuite\UsageEvents;

require __DIR__.'/SubscriptionFixture.php';
$db->run("SET timestamp = UNIX_TIMESTAMP('2027-03-01 00:00:00')");
$billing = $identity->addCompany($admin,'BILL-'.$tag,'计量运营');
$fixture = signedSubscriptionFixture($db,$admin,$billing,'web'.$tag);
$billingOps = new Operations($db);
$opening = $fixture['open'] + $fixture['branches'][0];
if ($openingEvidence = getenv('CRM_TEST_OPENING_BROWSER_EVIDENCE')) {
    $billingOps->execute($admin,$billing,'plan.publish','fixture-future-rate',['code'=>'TEAMS','name'=>'协作订阅新版',
        'previous_revision'=>1,'effective_on'=>'2027-04-01','currency'=>'CNY','monthly_fee'=>'199.00','service_level'=>'priority',
        'metrics'=>[['metric'=>'api_calls','included_units'=>250,'overage_fee'=>'3.00']]]);
    $openingEmail = 'opening.'.$tag.'@example.test';
    $openingUser = $identity->addUser($admin,'订阅销售运营',$openingEmail,$password);
    $identity->membership($admin,$billing,$openingUser,'manager',true);
    $identity->membership($admin,$opening['service_company_id'],$openingUser,'manager',true);
    $process = proc_open(['node',__DIR__.'/subscription-opening-browser.cjs',$openingEvidence],
        [0=>['pipe','r'],1=>STDOUT,2=>STDERR], $pipes, null, getenv()+[
            'CRM_BROWSER_EMAIL'=>$openingEmail,'CRM_BROWSER_PASSWORD'=>$password,'CRM_BROWSER_BILLING_ID'=>(string)$billing,
            'CRM_BROWSER_OPENING'=>json_encode($opening,JSON_THROW_ON_ERROR),
        ]);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start subscription opening browser test');
    }
    fclose($pipes[0]);
    same(0,proc_close($process),'Desktop and phone can review signed terms, and phone can confirm opening');
    same(1,$db->row('SELECT COUNT(*) n FROM subscriptions WHERE agreement_id=?',[$fixture['agreement']])['n'],
        'Both previews lead to only one confirmed subscription');
}
$subscription = $billingOps->execute($admin,$billing,'subscription.open','activate',
    $opening)['result']['subscription_id'];
$simulationRoute = '/api.php?'.http_build_query(['company'=>$billing,'resource'=>'entitlement-simulation','plan'=>$opening['plan_id'],
    'signed_on'=>'2027-04-01','service_company'=>$opening['service_company_id'],'service_account'=>$opening['service_account_id'],
    'subscription'=>$subscription,'balance_on'=>'2027-04-01']);
if ($openingEvidence) {
    $manager = new WorkbenchClient($base);
    $manager->login($openingEmail,$password);
    $result = $manager->call($simulationRoute);
    same(200,$result['code'],'Product manager can read the simulation endpoint');
    $simulation = json_decode($result['body'],true,flags:JSON_THROW_ON_ERROR);
    same([2,250,1,100],[$simulation['entitlement_rev'],$simulation['metrics'][0]['balance_units'],
        $simulation['actual']['entitlement_rev'],$simulation['actual']['metrics'][0]['balance_units']],
        'HTTP simulation and frozen customer balance match the two versioned views');
}
$meterEmail = 'meter.'.$tag.'@example.test';
$user = $identity->addUser($admin,'计量对接人',$meterEmail,$password);
$identity->membership($admin,$billing,$user,'meter',true);
$meter = new WorkbenchClient($base);
$meter->login($meterEmail,$password);
same(403,$meter->call($simulationRoute)['code'],'Meter role may read the original subscription but cannot simulate a new plan');
$route = "/subscriptions/$subscription/usage-events?company=$billing";
$event = ['source'=>'S1','event_id'=>'E82','occurred_at'=>'2027-02-28T16:00:00Z','units'=>10,'metric'=>'api_calls'];
$first = $meter->json($route,$event,'first');
same(200,$first['code'],'Canonical HTTP usage endpoint');
$accepted = json_decode($first['body'],true,flags:JSON_THROW_ON_ERROR);
same(['2027-03','accepted'],[$accepted['billing_period'],$accepted['disposition']],'Occurrence in Shanghai determines March');
same($accepted,json_decode($meter->json($route,$event,'first')['body'],true,flags:JSON_THROW_ON_ERROR),'Lost response returns original durable attempt');
foreach (['retry-2','retry-3'] as $key) {
    $duplicate = json_decode($meter->json($route,$event,$key)['body'],true,flags:JSON_THROW_ON_ERROR);
    same([$accepted['usage_id'],'duplicate'],[$duplicate['usage_id'],$duplicate['disposition']],'Delivery retries only add trace evidence');
}
$changed = array_replace($event,['units'=>12]);
$reply = $meter->json($route,$changed,'first');
same(409,$reply['code'],'Changed body at original idempotency key refused');
$conflict = json_decode($reply['body'],true,flags:JSON_THROW_ON_ERROR)['details'];
same([$accepted['usage_id'],'conflict'],[$conflict['usage_id'],$conflict['disposition']],'Conflict references original accepted event');
same($conflict['attempt_id'],json_decode($meter->json($route,$changed,'first')['body'],true,flags:JSON_THROW_ON_ERROR)['details']['attempt_id'],'Repeated conflict keeps one review item');
$queue = $meter->call("/api.php?company=$billing&resource=usage-attempts&id=$subscription");
same([$conflict['attempt_id']],array_column(json_decode($queue['body'],true,flags:JSON_THROW_ON_ERROR)['items'],'id'),'Conflict survives HTTP error and appears in operator queue');
$detail = $meter->call("/api.php?company=$billing&resource=subscriptions&id=$subscription&date=2027-03-01");
$metric = json_decode($detail['body'],true,flags:JSON_THROW_ON_ERROR)['metrics'][0];
same([10,90],[$metric['used_units'],$metric['balance_units']],'Three deliveries of ten units only reduce balance by ten');
$invalid = $meter->json($route,array_replace($event,['units'=>0]),'bad');
same([422,'units'],[$invalid['code'],json_decode($invalid['body'],true,flags:JSON_THROW_ON_ERROR)['details']['field']],'Invalid measurement identifies its field');
same(405,$meter->call($route)['code'],'Usage ingestion is POST only');
same(404,$meter->json("/subscriptions/$subscription/usage-events?company=$b",$event,'wrong-company')['code'],'Foreign ledger remains invisible');
$page = "/?company=$billing&view=subscriptions&id=$subscription&date=2027-03-01";
$inbox = $meter->call($page);
same(200,$inbox['code'],'Meter opens a dated subscription in the workbench');
same(true,str_contains($inbox['body'],'待核查差异') && str_contains($inbox['body'],'E82'),'Operator can see persisted event discrepancy in the UI');
$group = $meter->call($page.'&usage_day=2027-02-28&usage_source=S1&usage_event=E82&disposition=conflict');
same(true,str_contains($group['body'],'已入账 1 · 重复投递 2 · 差异 1'),'Conflict filter retains the original accepted and duplicate counts for the same source event');
same(true,str_contains($group['body'],'计费期间 2027-03'),'Receipt preserves the billing period when UTC occurrence and billing date differ');
foreach (['usage_day=2027-03-01','usage_source=s1'] as $otherFilter) {
    same(true,str_contains($meter->call($page.'&'.$otherFilter)['body'],'没有符合条件的来源事件'), 'The group filter matches UTC day and the exact case-sensitive source');
}
$receiptPath = $page.'&receipt_source=S1&receipt_event=E82';
same(404,$meter->call($page.'&receipt_source=S1&receipt_event=Other')['code'],'Receipt lookup cannot open an event outside the selected subscription');
if ($usageEvidence = getenv('CRM_TEST_USAGE_BROWSER_EVIDENCE')) {
    $process = proc_open(['node',__DIR__.'/subscription-usage-browser.cjs',$usageEvidence], [0=>['pipe','r'],1=>STDOUT,2=>STDERR], $pipes, null,
        getenv()+['CRM_BROWSER_EMAIL'=>$meterEmail,'CRM_BROWSER_PASSWORD'=>$password,'CRM_BROWSER_SUBSCRIPTION_PATH'=>$page,
            'CRM_BROWSER_USAGE_ID'=>(string)$accepted['usage_id']]);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start usage receipt browser test');
    }
    fclose($pipes[0]);
    same(0,proc_close($process),'Desktop and phone meter can filter and expand the four linked receipts');
}
$clientEmail = 'subscriber.'.$tag.'@example.test';
$customerId = $identity->addUser($admin,'客户管理员',$clientEmail,$password);
$identity->membership($admin,$billing,$customerId,'subscriber',true);
$customer = new WorkbenchClient($base);
$customer->login($clientEmail,$password);
same(404,$customer->call($page)['code'],'Customer cannot guess a subscription before grant');
$billingOps->execute($admin,$billing,'subscription.viewer','grant',['id'=>$subscription,'user_id'=>$customerId,'allowed'=>true]);
$customerPage = $customer->call($page);
same(200,$customerPage['code'],'Customer granted the specific subscription can see the balance');
same(false,str_contains($customerPage['body'],'计量接收记录'),'Customer does not see raw integration attempts');
same([$subscription],array_column(json_decode($customer->call("/api.php?company=$billing&resource=subscriptions")['body'],true,flags:JSON_THROW_ON_ERROR)['items'],'subscription_id'),'Register honors individual customer grant');
$billingOps->execute($admin,$billing,'subscription.viewer','revoke',['id'=>$subscription,'user_id'=>$customerId,'allowed'=>false]);
same(404,$customer->call($page)['code'],'Revocation removes detail on the existing session');
$billingOps->execute($admin,$billing,'subscription.viewer','restore',['id'=>$subscription,'user_id'=>$customerId,'allowed'=>true]);
$clients = [];
$billingLogins = [];
foreach (['service','finance'] as $role) {
    $login = $role.'.billing.'.$tag.'@example.test';
    $uid = $identity->addUser($admin,$role === 'finance' ? '测试财务吴澄' : $role,$login,$password);
    $identity->membership($admin,$billing,$uid,$role,true);
    if ($role === 'service') {
        $billingOps->execute($admin,$billing,'service.grant','grant-agent',['agreement_id'=>$fixture['agreement'],'user_id'=>$uid,'allowed'=>true]);
    }
    $clients[$role] = new WorkbenchClient($base);
    $clients[$role]->login($login,$password);
    $billingLogins[$role] = ['email' => $login, 'id' => $uid];
}
$additional = json_decode($meter->json($route,array_replace($event,['units'=>110,'event_id'=>'E83','occurred_at'=>'2027-03-12T12:00:00Z']),'last110')['body'],true,flags:JSON_THROW_ON_ERROR);
$post = static function (WorkbenchClient $who,string $action,array $fields,string $key) use ($billing): array {
    $reply = $who->json('/api.php?company='.$billing,['action'=>$action,'data'=>$fields],$key);
    return [$reply['code'],json_decode($reply['body'],true,flags:JSON_THROW_ON_ERROR)];
};
$get = static fn(WorkbenchClient $who,int $id): array => json_decode($who->call("/api.php?company=$billing&resource=statement&id=$id")['body'],true,flags:JSON_THROW_ON_ERROR);
$finance = $clients['finance'];
$agent = $clients['service'];
[$status,$draft] = $post($finance,'billing.draft',['id'=>$subscription,'period'=>'2027-03'],'draft-mar');
same(200,$status,'Finance previews March');
$bill = $draft['result'];
$march = $bill['statement_id'];
$ref = ['id'=>$march,'version'=>$bill['statement_rev']];
$over = array_values(array_filter($get($finance,$march)['lines'],fn($line)=>$line['kind']==='overage'))[0];
same([4000,20,$additional['usage_id']],[$over['amount_minor'],$over['quantity'],$over['usage_id']],'120 total units yield 40 currency units above quota');
$checkBillBrowser = static function (string $stage, array $data = []) use ($base, $page, $password, $billingLogins, $ref, $over): void {
    if (!$output = getenv('CRM_TEST_BILL_REVIEW_EVIDENCE')) {
        return;
    }
    $fixture = json_encode($data + ['url' => $base, 'page' => $page, 'password' => $password,
        'finance' => $billingLogins['finance'], 'statement' => $ref, 'overage' => $over], JSON_THROW_ON_ERROR);
    $process = proc_open(['node', __DIR__ . '/bill-review-browser.cjs', $stage, $output],
        [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, dirname(__DIR__), getenv() + ['CRM_BROWSER_BILL' => $fixture]);
    same(0, is_resource($process) ? proc_close($process) : -1, 'Finance statement ' . $stage . ' browser acceptance');
};
$checkBillBrowser('review');
same(200,$post($finance,'billing.lock',$ref+['digest'=>$bill['digest']],'lock-mar')[0],'Finance locks March');
$dispute = $post($agent,'dispute.raise',$ref+['line_id'=>$over['id'],'units'=>5,'reason'=>'核实五次重复调用'],'dispute')[1]['result'];
$decision = $ref+['dispute_id'=>$dispute['dispute_id'],'dispute_rev'=>1,'decision'=>'held','reason'=>'等待服务端复核'];
same(403,$post($agent,'dispute.decide',$decision,'invalid-decision')[0],'Service cannot decide its own dispute');
same(200,$post($finance,'dispute.decide',$decision,'hold')[0],'Finance holds disputed units');
same(1000,$get($finance,$march)['disputed_minor'],'Only ten currency units frozen');
$heldDispute = $get($finance, $march)['disputes'][0];
same(['测试财务吴澄', $billingLogins['finance']['id']], [$heldDispute['reviewer_name'], $heldDispute['decided_by']],
    'Finance can resolve reviewer identity from a held dispute.');
same(false, array_key_exists('reviewer_name', $get($customer, $march)['disputes'][0]),
    'A granted subscriber does not receive the internal reviewer name.');
$checkBillBrowser('held', ['dispute' => $dispute['dispute_id']]);
same(409,$post($finance,'billing.payment',$ref+['amount'=>'140','received_on'=>'2027-04-01','receipt_no'=>'BANK-ONE'],'bank-block')[0],'Collection of held amount rejected');
same(200,$post($finance,'billing.payment',$ref+['amount'=>'130','received_on'=>'2027-04-01','receipt_no'=>'BANK-ONE'],'bank-130')[0],'Undisputed balance can be settled');
same(13000,$get($finance,$march)['paid_minor'],'Bank receipt stored in minor units');
same($march,$post($finance,'billing.draft',['id'=>$subscription,'period'=>'2027-03'],'repeat-mar')[1]['result']['statement_id'],'Rerun during hold cannot issue another bill');
same(0,$get($finance,$march)['collectible_minor'],'No collectible balance while difference is held');
$acceptedCredit = $post($finance,'dispute.decide',array_replace($decision,['dispute_rev'=>2,'decision'=>'credited','reason'=>'五次重复调用已确认']),'decide')[1]['result'];
$april = $post($finance,'billing.draft',['id'=>$subscription,'period'=>'2027-04'],'draft-apr')[1]['result'];
$aprilId = $april['statement_id'];
same(9000,$april['total_minor'],'April fixed fee 100 minus credit 10');
$post($finance,'billing.lock',['id'=>$aprilId,'version'=>$april['statement_rev'],'digest'=>$april['digest']],'lock-apr');
$checkBillBrowser('adjustment', ['adjustment' => $aprilId]);
same(404,$meter->call("/api.php?company=$billing&resource=statement&id=$march")['code'],'Meter role cannot read billing records');
$seenCredits = [];
foreach (['service'=>$agent,'finance'=>$finance,'subscriber'=>$customer] as $role=>$reader) {
    $previous = $get($reader,$march);
    $next = $get($reader,$aprilId);
    same(4000,array_values(array_filter($previous['lines'],fn($l)=>$l['kind']==='overage'))[0]['amount_minor'],'Original locked amount remains 40 for each reader');
    $seenCredits[$role] = $next['credits'][0]['id'];
    $negative = array_values(array_filter($next['lines'],fn($l)=>$l['kind']==='adjustment'))[0];
    same([-1000,$additional['usage_id'],$over['id']],[$negative['amount_minor'],$negative['usage_id'],json_decode($negative['detail'],true)['original_line']],'Next statement traces minus ten to original usage and bill line');
    same([$acceptedCredit['credit_id'],$acceptedCredit['credit_id']],[$previous['credits'][0]['id'],$next['credits'][0]['id']],'All roles trace the same adjustment ID');
    $screen = $reader->call($page.'&statement='.$aprilId);
    same(true,$screen['code']===200 && str_contains($screen['body'],'跨期调整') && str_contains($screen['body'],'-10.00'),'April adjustment visible in authenticated HTML');
}
$csv = $finance->call("/export.php?company=$billing&statement=$aprilId");
same(true,$csv['code']===200 && str_contains($csv['body'],'adjustment') && str_contains($csv['body'],'-1000'),'Finance can export the reviewed invoice and its credit');
same(403,$customer->call("/export.php?company=$billing&statement=$aprilId")['code'],'Private invoice interface requires finance permission');
$paymentCsv = "statement_id,revision,receipt_no,received_on,amount\n$aprilId,1,APR-1,2027-05-02,42.50\n";
same(409,$post($finance,'billing.import-payments',['csv'=>$paymentCsv."$aprilId,1,APR-2,2027-05-02,60.00\n"],'batch-fail')[0],'One bad payment rolls back earlier rows in the same file');
same(0,$get($finance,$aprilId)['paid_minor'],'Failed import leaves no partial collection');
same(200,$post($finance,'billing.import-payments',['csv'=>$paymentCsv],'batch-ok')[0],'Finance imports bank statement CSV');
same(200,$post($finance,'billing.import-payments',['csv'=>$paymentCsv],'batch-repeat')[0],'Payment import may be safely redelivered');
same(4250,$get($finance,$aprilId)['paid_minor'],'Actual bank receipt reconciled only once');

$recipients = [];
$retentionLogins = [];
foreach (['owner', 'peer'] as $role) {
    $address = $role . '.retention.' . $tag . '@example.test';
    $id = $identity->addUser($admin, '续约 ' . $role, $address, $password);
    $identity->membership($admin, $billing, $id, 'success', true);
    $session = new WorkbenchClient($base);
    $session->login($address, $password);
    $recipients[$role] = [$id, $session];
    $retentionLogins[$role] = $address;
}
[$ownerId, $assigned] = $recipients['owner'];
[, $unassigned] = $recipients['peer'];
$fixtureWrite = static fn (string $action, array $fields): array => $billingOps->execute(
    $admin, $billing, $action, 'retention-web-' . bin2hex(random_bytes(12)), $fields,
)['result'];
$fixtureWrite('success.assign', ['agreement_id' => $fixture['agreement'], 'agreement_version' => 1,
    'owner_id' => $ownerId, 'reason' => '指派案例负责人']);
$priorHealth = $fixtureWrite('success.health', ['agreement_id' => $fixture['agreement']]);
$health = $fixtureWrite('success.health', ['agreement_id' => $fixture['agreement']]);
// Seed a second recorded model in the isolated fixture without changing the live scorer.
$db->run('UPDATE health_snapshots SET model_version = 2 WHERE company_id = ? AND id = ?', [$billing, $health['id']]);
$healthPath = "/?company=$billing&view=success-contracts&id=" . $fixture['agreement'];
$healthPage = $assigned->call($healthPath);
same(true, str_contains($healthPage['body'], '评分模型 v1') && str_contains($healthPage['body'], '评分模型 v2'),
    'History labels each persisted model before opening the evidence.');
same(404, $unassigned->call($healthPath . '&snapshot=' . $priorHealth['id'])['code'],
    'A historical evidence link still requires the contract assignment.');
$contractRenewal = $fixtureWrite('renewal.scan', ['as_of' => '2027-12-01', 'window_days' => 31])['items'][0];
$contact = (new Contacts($db))->save($admin, $billing, $fixture['payer'], ['name' => '续约联系人', 'job_title' => '采购负责人', 'email' => 'buyer@example.test']);
$fixtureWrite('contact.permission', ['account_id' => $fixture['payer'], 'id' => $contact['id'], 'version' => 1, 'purpose' => 'success',
    'channel' => 'email', 'allowed' => true, 'evidence' => 'CONTACT-CONSENT']);
$job = $fixtureWrite('outreach.queue', ['id' => $contractRenewal['id'], 'version' => 1, 'contact_id' => $contact['id'],
    'channel' => 'email', 'message' => '本月续约安排']);
$fixtureWrite('outreach.process', ['id' => $job['id'], 'version' => $job['version']]);
$anotherCycle = $fixtureWrite('subscription.open', array_replace($fixture['open'] + $fixture['branches'][0],
    ['term_start' => '2027-05-01', 'term_end' => '2027-07-01']))['subscription_id'];
$renewal = $fixtureWrite('retention.scan', ['month' => '2027-04'])['items'][0]['renewal_id'];
$boardCursor = $renewal + 1;
$boardPath = "/?company=$billing&view=retention&month=2027-04&before=$boardCursor";
$detailPath = $boardPath . "&id=$renewal";
$boardScreen = $assigned->call($boardPath);
same(200, $boardScreen['code'], 'Assigned success user opens April renewal board');
same(true, str_contains($boardScreen['body'], '集团付款主体') && str_contains($boardScreen['body'], "id=\"retention-$renewal\""),
    'Board names the payer and gives the case a return anchor');
$caseScreen = $assigned->call($detailPath);
same(200, $caseScreen['code'], 'Assigned success user opens renewal detail');
same(true, str_contains($caseScreen['body'], 'snapshot=' . $health['id'] . '#health-snapshot')
    && str_contains($caseScreen['body'], '#outreach-' . $job['id']) && str_contains($caseScreen['body'], '仅有演练回执'),
    'Case links source evidence and identifies simulated outreach');
same(true, str_contains($caseScreen['body'], htmlspecialchars($boardPath) . "#retention-$renewal"),
    'Case can return to the original month and page');
same(false, str_contains($caseScreen['body'], "id=$anotherCycle#subscription-statements"), 'Different subscription cycle is excluded');
$renewalBill = "/?company=$billing&view=subscriptions&month=2027-04&renewal_case=$renewal&renewal_before=$boardCursor&id=$subscription";
same(true, str_contains($caseScreen['body'], htmlspecialchars($renewalBill) . '#subscription-statements'), 'Case links to the related subscription bills');
$billScreen = $assigned->call($renewalBill . "&date=2027-04-30&statement=$aprilId");
same(200, $billScreen['code'], 'Success user can open the locked April statement from the linked subscription');
$returnLink = "/?company=$billing&view=retention&month=2027-04&id=$renewal&before=$boardCursor";
same(true, str_contains($billScreen['body'], htmlspecialchars($returnLink)), 'Locked statement retains the original case and filter');
same(true, str_contains($billScreen['body'], '跨期调整'), 'Locked statement retains the adjustment lines');
same(404, $unassigned->call($detailPath)['code'], 'Same-company success user without the assignment cannot open the case');
same(404, $unassigned->call($renewalBill . "&statement=$aprilId")['code'], 'Renewal context cannot grant billing access');
same(404, $assigned->call("/?company=$b&view=retention&month=2027-04&id=$renewal")['code'], 'Direct links respect company scope');
[$followStatus] = $post($assigned, 'retention.follow', ['id' => $renewal, 'version' => 1,
    'follow_up' => '2027-04-22', 'forecast' => '1150.00', 'reason' => '与采购负责人核对续期范围'], 'assigned-follow');
same(200, $followStatus, 'Assigned user can save the next action from the case');
same(true, str_contains($assigned->call($detailPath)['body'], '与采购负责人核对续期范围'), 'Case reads back the persisted follow-up');

$usd = signedSubscriptionPlanFixture($db, $admin, $billing, $fixture['payer'], 'usd' . $tag, 10, 'USD', 'TEAMS-USD', '60.00');
$usdSubscription = $fixtureWrite('subscription.open', $usd + $fixture['branches'][0])['subscription_id'];
$fixtureWrite('success.assign', ['agreement_id' => $usd['agreement_id'], 'agreement_version' => 1,
    'owner_id' => $ownerId, 'reason' => '同一付款主体的美元合同']);
$usdRenewal = $fixtureWrite('retention.scan', ['month' => '2027-04'])['items'][0]['renewal_id'];
$usdBill = $fixtureWrite('billing.draft', ['id' => $usdSubscription, 'period' => '2027-04']);
$fixtureWrite('billing.lock', ['id' => $usdBill['statement_id'], 'version' => $usdBill['statement_rev'], 'digest' => $usdBill['digest']]);
$summary = json_decode($assigned->call("/api.php?company=$billing&resource=retention&month=2027-04")['body'], true, flags: JSON_THROW_ON_ERROR);
same(['CNY' => 115000, 'USD' => 72000], array_map('intval', array_column($summary['summary'], 'forecast_minor', 'currency')),
    'The same payer has two forecast subtotals, no conversion or cross-currency amount');
same([[$fixture['payer'], 'USD'], [$fixture['payer'], 'CNY']], array_map(static fn (array $case): array => [$case['payer_id'], $case['currency']], $summary['items']),
    'Both distinct currency cases use the same signed payer');

if ($browserScript = getenv('CRM_TEST_RETENTION_BROWSER')) {
    $manager = 'change.manager.' . $tag . '@example.test';
    $managerId = $identity->addUser($admin, '合同经理', $manager, $password);
    $identity->membership($admin, $billing, $managerId, 'manager', true);
    $plan = $fixtureWrite('plan.publish', ['code'=>'TEAMS-UPGRADE','name'=>'协作增强','previous_revision'=>0,
        'effective_on'=>'2027-04-01','currency'=>'CNY','monthly_fee'=>'160.00','service_level'=>'priority',
        'metrics'=>[['metric'=>'api_calls','included_units'=>150,'overage_fee'=>'2.00']]]);
    $environment = array_merge(getenv(), ['CRM_TEST_RETENTION_FIXTURE' => json_encode([
        'url' => $base, 'logins' => $retentionLogins, 'password' => $password,
        'board' => $boardPath, 'casePath' => $detailPath, 'billPath' => $renewalBill . "&statement=$aprilId",
        'renewal' => $renewal, 'subscription' => $subscription, 'statement' => $aprilId,
        'health' => $health['id'], 'priorHealth' => $priorHealth['id'], 'outreach' => $job['id'], 'cursor' => $boardCursor,
        'changeManager' => $manager, 'changePlan' => $plan['plan_id'],
        'changePath' => "/?company=$billing&view=subscriptions&id=$subscription&date=2027-04-30",
        'cancellationPath' => "/?company=$billing&view=subscriptions&id=$anotherCycle&date=2027-05-20",
        'currencyBoard' => "/?company=$billing&view=retention&month=2027-04",
        'usdRenewal' => $usdRenewal, 'usdSubscription' => $usdSubscription, 'usdStatement' => $usdBill['statement_id'],
    ], JSON_THROW_ON_ERROR)]);
    $browser = proc_open(['node', $browserScript], [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, dirname(__DIR__), $environment);
    same(0, is_resource($browser) ? proc_close($browser) : -1, 'Renewal browser acceptance');
}

for ($index = 0; $index < CustomerSuite\WorklistPage::SIZE; $index++) {
    $db->run('INSERT INTO health_snapshots
        (company_id,account_id,agreement_id,agreement_revision,score,band,signals,model_version,captured_by,captured_at)
        SELECT company_id,account_id,agreement_id,agreement_revision,score,band,signals,model_version,captured_by,
            DATE_SUB(captured_at, INTERVAL 1 DAY) FROM health_snapshots WHERE company_id = ? AND id = ?',
        [$billing, $priorHealth['id']]);
}
$healthResource = "/api.php?company=$billing&resource=success-contracts&id=" . $fixture['agreement'];
$healthFirst = json_decode($assigned->call($healthResource)['body'], true, flags: JSON_THROW_ON_ERROR);
$healthNext = json_decode($assigned->call($healthResource . '&cursor=' . rawurlencode($healthFirst['health_next_cursor']))['body'],
    true, flags: JSON_THROW_ON_ERROR);
same([50, 2, null], [count($healthFirst['health']), count($healthNext['health']), $healthNext['health_next_cursor']],
    'All health snapshots remain accessible beyond the first page.');
same([], array_intersect(array_column($healthFirst['health'], 'id'), array_column($healthNext['health'], 'id')),
    'Tied capture timestamps do not duplicate snapshots across pages.');

$renewalWindowBoard = new SubscriptionRenewals($db);
$renewalWindowActor = new Access($db, $ownerId);
$insertWindowCase = static function (int $source, string $termEnd) use ($db, $billing): int {
    $case = $db->row('SELECT agreement_id,agreement_revision,payer_id,currency,forecast_minor,exposure,owner_id
        FROM subscription_renewals WHERE company_id=? AND id=?', [$billing, $source]);
    $existing = $db->row('SELECT id FROM subscription_renewals WHERE company_id=? AND agreement_id=? AND term_end=?',
        [$billing, $case['agreement_id'], $termEnd]);
    return $existing['id'] ?? $db->insert(
        'INSERT INTO subscription_renewals (company_id,agreement_id,agreement_revision,payer_id,currency,forecast_minor,exposure,owner_id,term_end)
         VALUES (?,?,?,?,?,?,?,?,?)', [$billing, ...array_values($case), $termEnd],
    );
};
$windowDate = new DateTimeImmutable('today', new DateTimeZone('UTC'));
$windowFacts = [];
foreach ([0 => 'expired', 1 => 'soon', 30 => 'soon', 31 => 'later'] as $days => $window) {
    $due = $windowDate->modify("+$days days");
    $termEnd = $due->format('Y-m-d');
    $item = $insertWindowCase($renewal, $termEnd);
    $month = $due->modify('-1 day')->format('Y-m');
    $cases = $renewalWindowBoard->board($renewalWindowActor, $billing, $month, PHP_INT_MAX, true);
    same(true, in_array($item, array_column($cases['windows'][$window] ?? [], 'id'), true), 'Renewal lies in its calendar date window');
    $windowFacts[] = ['days' => $days, 'date' => $termEnd, 'window' => $window, 'id' => $item];
}
$expectedOrder = [];
for ($day = 2; $day <= 30; $day++) {
    $date = sprintf('2099-08-%02d', $day);
    $firstId = $insertWindowCase($renewal, $date);
    $secondId = $insertWindowCase($usdRenewal, $date);
    array_push($expectedOrder, $secondId, $firstId);
}
$firstWindowPage = $renewalWindowBoard->board($renewalWindowActor, $billing, '2099-08', PHP_INT_MAX, true);
$nextWindowPage = $renewalWindowBoard->board($renewalWindowActor, $billing, '2099-08', $firstWindowPage['next_before'], true);
same($expectedOrder, array_column([...$firstWindowPage['items'], ...$nextWindowPage['items']], 'id'), 'Renewal due date and numeric tie-break survive pagination');
same([50, 8, null], [count($firstWindowPage['items']), count($nextWindowPage['items']), $nextWindowPage['next_before']], 'Each case is returned on exactly one page');
if ($windowEvidence = getenv('CRM_TEST_RENEWAL_WINDOW_EVIDENCE')) {
    file_put_contents($windowEvidence, json_encode(['as_of' => $windowDate->format('Y-m-d'), 'windows' => $windowFacts,
        'page_sizes' => [50, 8], 'case_ids_in_order' => $expectedOrder, 'currency_projection_preserved' => true], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
}

if ($evidenceFile=getenv('CRM_SUBSCRIPTION_EVIDENCE')) {
    $details=$get($customer,$aprilId);
    file_put_contents($evidenceFile,json_encode(['input'=>[$event,array_replace($event,['units'=>110,'event_id'=>'E83','occurred_at'=>'2027-03-12T12:00:00Z'])],
        'accepted'=>[$accepted,$additional],'conflict_payload'=>$changed,'conflict_receipt'=>$conflict,'original_overage'=>$over,
        'review_decision'=>$acceptedCredit,'april_lines'=>$details['lines'],'same_credit_id_seen_by'=>$seenCredits,'bank_receipts'=>$details['payments']],
        JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL);
}
$billingOps->execute($admin,$billing,'pilot.change','stop',['version'=>1,'state'=>'draining']);
same(409,$meter->json($route,array_replace($event,['event_id'=>'E84']),'after-stop')['code'],'Draining stops first-time metering');
same($accepted['usage_id'],json_decode($meter->json($route,$event,'first')['body'],true,flags:JSON_THROW_ON_ERROR)['usage_id'],'Prior receipt survives draining');
same(true,str_contains($finance->call("/export.php?company=$billing&kind=billing-open")['body'],'usage_conflict'),'Open conflict export includes held item');
$reviewPath = $receiptPath.'&usage_source=S1&disposition=conflict';
$review = $meter->call($reviewPath,'POST',http_build_query(['csrf'=>$meter->csrf,'action'=>'usage.review','request_key'=>'review',
    'data'=>['id'=>$subscription,'attempt_id'=>$conflict['attempt_id'],'reason'=>'使用 S1 的原始事件，拒绝修改数量']]),
    ['Content-Type: application/x-www-form-urlencoded']);
same(303,$review['code'],'Operator can drain earlier conflict from the grouped workbench');
same(true,in_array('Location: '.$page.'&disposition=conflict&usage_source=S1&receipt_source=S1&receipt_event=E82#usage-event-result',$review['headers'],true),
    'Review returns to the same filtered receipt');
same(false,str_contains($finance->call("/export.php?company=$billing&kind=billing-open")['body'],'usage_conflict'),'Resolved conflict no longer outstanding');
same(true,str_contains($meter->call($receiptPath)['body'],'核查结论 使用 S1 的原始事件，拒绝修改数量'),'Reopening the original group preserves the conflict review');

$usageView = new UsageEvents($db);
$meterActor = new Access($db,$user);
for ($number = 1; $number <= 51; $number++) {
    rejects(409,fn()=>$usageView->ingest($meterActor,$billing,$subscription,'first',
        array_replace($event,['source'=>'paging','event_id'=>'same-time-'.$number])),'Reused request key keeps a distinct unmatched conflict');
}
$usageFilters = ['usage_source'=>'paging','usage_day'=>'2027-02-28','disposition'=>'conflict'];
$firstUsagePage = $usageView->workbench($meterActor,$billing,$subscription,$usageFilters);
$lastUsagePage = $usageView->workbench($meterActor,$billing,$subscription,$usageFilters+$firstUsagePage['next']);
same(array_map(fn($number)=>'same-time-'.$number,range(51,1)),array_column([...$firstUsagePage['events'],...$lastUsagePage['events']],'source_event_id'),
    'Equal occurrence timestamps use the original attempt ID as a stable descending tie-break');
same([50,1,[]],[count($firstUsagePage['events']),count($lastUsagePage['events']),$lastUsagePage['next']],
    'Each source event appears on one page only');
same([null,null],[$lastUsagePage['events'][0]['usage_id'],$lastUsagePage['events'][0]['billing_period']],
    'An unmatched conflict cannot acquire a usage ID or billing period');
