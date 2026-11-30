<?php

declare(strict_types=1);

use CustomerSuite\Access;
use CustomerSuite\Contacts;
use CustomerSuite\Identity;
use CustomerSuite\Input;
use CustomerSuite\Operations;
use CustomerSuite\Queries;
use CustomerSuite\RenewalFollowupRules;
use CustomerSuite\RenewalFollowups;
use CustomerSuite\RenewalMailGateway;
use CustomerSuite\SubscriptionRenewals;
use CustomerSuite\UsageEvents;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/SubscriptionFixture.php';

$tag = bin2hex(random_bytes(5));
$identity = new Identity($db);
$existing = $db->row('SELECT id FROM users WHERE is_admin=1 ORDER BY id LIMIT 1');
$password = 'Sandbox-' . bin2hex(random_bytes(16));
$admin = new Access($db, $existing['id'] ?? $identity->bootstrap('自动续约测试', $tag . '@example.test', $password));
$company = $identity->addCompany($admin, 'FUP-' . $tag, '自动续约公司');
$other = $identity->addCompany($admin, 'OTHER-' . $tag, '独立公司');
$ops = new Operations($db);
$queries = new Queries($db);
$rules = new RenewalFollowupRules($db);
$followups = new RenewalFollowups($db);
$contacts = new Contacts($db);
$write = static fn (string $action, array $data, ?Access $actor = null, ?int $scope = null): array =>
    $ops->execute($actor ?? $admin, $scope ?? $company, $action, bin2hex(random_bytes(16)), $data)['result'];
$now = static fn (string $instant): DateTimeImmutable => new DateTimeImmutable($instant, new DateTimeZone('UTC'));
$at = static fn (string $stamp) => $db->run("SET timestamp=UNIX_TIMESTAMP(?)", [$stamp]);
$at('2027-03-01 00:00:00');
$fixture = signedSubscriptionFixture($db, $admin, $company, $tag, 18);
$foreign = signedSubscriptionFixture($db, $admin, $other, 'o' . $tag, 6);
$manager = new Access($db, $identity->addUser($admin, '续约运营', 'fup-mgr-' . $tag . '@example.test', $password));
$owner = new Access($db, $identity->addUser($admin, '客户经理', 'fup-owner-' . $tag . '@example.test', $password));
$identity->membership($admin, $company, $manager->userId, 'manager', true);
$identity->membership($admin, $company, $owner->userId, 'success', true);
$identity->membership($admin, $company, $owner->userId, 'approver', true);
$write('success.assign', ['agreement_id' => $fixture['agreement'], 'agreement_version' => 1, 'owner_id' => $owner->userId, 'reason' => '分配续约']);
$write('success.assign', ['agreement_id' => $foreign['agreement'], 'agreement_version' => 1, 'owner_id' => $admin->userId, 'reason' => '独立公司'], scope: $other);
$email = 'fup-' . $tag . '@example.test';
$saved = $contacts->save($admin, $company, $fixture['payer'], ['name' => '客户联系人', 'job_title' => '采购负责人', 'email' => $email]);
$permission = ['purpose' => 'success', 'channel' => 'email', 'allowed' => true, 'evidence' => 'FUP-CONSENT'];
$contacts->permission($admin, $company, $fixture['payer'], $saved['id'], 1, $permission);
$separate = $contacts->save($admin, $other, $foreign['payer'], ['name' => '独立联系人', 'job_title' => '采购负责人', 'email' => 'foreign-' . $tag . '@example.test']);
$contacts->permission($admin, $other, $foreign['payer'], $separate['id'], 1, $permission);

$open = array_replace($fixture['open'], ['term_end' => '2027-05-29']);
$main = $write('subscription.open', $open + $fixture['branches'][0])['subscription_id'];
$zero = $write('subscription.open', $open + $fixture['branches'][1])['subscription_id'];
$external = $write('subscription.open', array_replace($foreign['open'], ['term_end' => '2027-05-29']) + $foreign['branches'][0], scope: $other)['subscription_id'];

$meter = new UsageEvents($db);
$event = static function (int $id, int $scope, string $day, int $units) use ($meter, $admin): array {
    $ref = $id . '-' . $day;
    return $meter->ingest($admin, $scope, $id, $ref,
        ['source' => 'renewal-fixture', 'event_id' => $ref, 'metric' => 'api_calls', 'occurred_at' => $day . 'T12:00:00Z', 'units' => $units]);
};
$at('2027-03-27 12:00:00');
$early = $event($main, $company, '2027-03-27', 1000);
$event($external, $other, '2027-03-27', 1000);
$at('2027-04-26 12:00:00');
$event($main, $company, '2027-04-26', 600);
$event($zero, $company, '2027-04-26', 600);
$event($external, $other, '2027-04-26', 600);
$at('2027-05-01 09:00:00');
$bills = [];
foreach ([$main => $company, $zero => $company, $external => $other] as $id => $scope) {
    foreach (['2027-03' => '2027-04-30', '2027-04' => '2027-05-30'] as $period => $due) {
        $bill = $write('billing.draft', ['id' => $id, 'period' => $period], scope: $scope);
        $bill = $write('billing.lock', ['id' => $bill['statement_id'], 'version' => $bill['statement_rev'], 'digest' => $bill['digest'], 'due_on' => $due], scope: $scope);
        $bills[$id][$period] = $bill;
    }
}
$frozen = $now('2027-05-08T14:00:00Z');
$at('2027-05-06 12:00:00');
$cleared = $bills[$zero]['2027-03'];
$write('billing.payment', ['id' => $cleared['statement_id'], 'version' => $cleared['statement_rev'],
    'receipt_no' => 'SETTLED-' . $tag, 'received_on' => '2027-05-06', 'amount' => '100.00']);

$settings = ['plan_ids' => [$open['plan_id']], 'priority' => 10, 'expiry_days' => 30, 'overdue_days' => 7, 'drop_percent' => 30,
    'window_days' => 28, 'conditions' => 'any', 'metric' => 'api_calls', 'timezone' => 'Asia/Shanghai', 'quiet_start' => '21:00', 'quiet_end' => '09:00',
    'steps' => [['channel' => 'email', 'delay_hours' => 0, 'subject' => '确认续约计划', 'body' => '请回复确认您的续约时间。'],
        ['channel' => 'email', 'delay_hours' => 30, 'subject' => '续约提醒', 'body' => '请回复确认下一步。']]];
$save = ['code' => 'retention', 'version' => 0, 'settings' => $settings];
$write('followup.rule-save', $save, $manager);
$write('followup.rule-save', ['code' => 'lower', 'version' => 0, 'settings' => array_replace($settings, ['priority' => 30])], $manager);
rejects(403, fn () => $write('followup.rule-save', $save, $owner), 'Owner cannot publish rules');
rejects(422, fn () => $write('followup.rule-save', array_replace($save, ['code' => 'wrong-tenant', 'settings' => array_replace($settings,
    ['plan_ids' => [$foreign['open']['plan_id']]])]), $manager), 'Plans must belong to the rule company');
$report = $rules->preview($manager, $company, 'retention', 1, 0, $frozen);
$items = array_column($report['items'], null, 'subscription_id');
same([$main, $zero], array_keys($items), 'CRM-01 shows scoped preview rows only');
same([true, 'matched', 1000, 600, 40.0, 8], [$items[$main]['matched'], $items[$main]['usage']['status'],
    $items[$main]['usage']['baseline_units'], $items[$main]['usage']['recent_units'], (float) $items[$main]['usage']['drop_percent'],
    $items[$main]['billing']['statement']['days_overdue']], 'CRM-01 separate usage and overdue facts');
same([false, 'insufficient', 'clear'], [$items[$zero]['matched'], $items[$zero]['usage']['status'], $items[$zero]['billing']['status']],
    'CRM-01 a zero baseline is insufficient and a fully paid bill is clear');
same(false, str_contains(Input::json($report), '@example.test'), 'Preview hides recipient addresses');
rejects(404, fn () => $rules->preview($manager, $other, 'retention', 1, 0, $frozen), 'Company membership gates preview');
same([], $followups->scan($manager, $company, 0, $frozen)['items'], 'Draft rules cannot be scanned');
foreach (['lower', 'retention'] as $code) {
    $write('followup.rule-decide', ['code' => $code, 'version' => 1, 'decision' => 'publish'], $manager);
}
$scan = $followups->scan($manager, $company, 0, $frozen)['items'];
same(1, count($scan), 'CRM-02 one sequence for the one eligible subscription');
same([$main, 'retention', 1], [$scan[0]['subscription_id'], $scan[0]['rule'], $scan[0]['revision']], 'CRM-02 highest published priority wins');
same([], $followups->scan($manager, $company, 0, $frozen)['items'], 'CRM-02 repeated scan is idempotent');
$sequence = $scan[0]['id'];
$renewal = $scan[0]['renewal_id'];
$view = static fn (): array => $queries->read($owner, $company, 'retention', ['id' => $renewal]);
same('2027-05-09 01:00:00.000000', $view()['followups']['items'][0]['steps'][0]['scheduled_at'], 'CRM-02 actual quiet-period UTC schedule');
same([], $followups->advance($manager, $company, $frozen, static fn () => throw new RuntimeException('Sent during quiet time'))['items'], 'Quiet hours prevent requests');

$sent = [];
$lookups = [];
$gateway = static function (string $action, array $payload) use (&$sent, &$lookups): array {
    $key = $payload['idempotency_key'];
    if ($action === 'lookup') {
        $lookups[] = $key;
        return isset($sent[$key]) ? ['state' => 'accepted', 'reference' => 'FUP-FIRST'] : ['state' => 'not_accepted'];
    }
    $sent[$key][] = $payload;
    return ['state' => 'unknown'];
};
$write('followup.change', ['id' => $sequence, 'transition' => 'pause', 'reason' => '等待用户确认'], $owner);
$sendAt = $now('2027-05-09T01:00:00Z');
same([], $followups->advance($manager, $company, $sendAt, $gateway)['items'], 'Pause prevents claiming a due step');
$write('followup.change', ['id' => $sequence, 'transition' => 'resume', 'reason' => '客户经理确认'], $owner);
$uncertain = $followups->advance($manager, $company, $sendAt, $gateway)['items'][0];
same('unconfirmed', $uncertain['state'], 'CRM-04 lost response remains unconfirmed');
$key = array_key_first($sent);
same($email, $sent[$key][0]['address'], 'Dispatch resolves the consented payer contact only');
$reconcile = $followups->advance($manager, $company, $sendAt->modify('+1 minute'), $gateway)['items'][0];
same(['delivered', 'FUP-FIRST', [$key], 1], [$reconcile['state'], $reconcile['reference'], $lookups, count($sent[$key])],
    'CRM-04 lookup restores the original provider reference with one send');

$replyAt = $sendAt->modify('+2 minutes');
$secret = str_repeat('x', 48);
putenv('CRM_RENEWAL_REPLY_SECRET=' . $secret);
$message = ['type' => 'message.replied', 'event_id' => 'FUP-REPLY', 'idempotency_key' => $key, 'reference' => 'FUP-FIRST',
    'from' => $email, 'occurred_at' => $replyAt->format(DATE_ATOM)];
$body = Input::json($message);
$timestamp = (string) $replyAt->getTimestamp();
$signature = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
rejects(401, fn () => RenewalMailGateway::authenticateReply($timestamp, $signature, $body . ' ', $replyAt->getTimestamp()), 'Rejects tampered reply envelope');
$signedEvent = RenewalMailGateway::authenticateReply($timestamp, $signature, $body, $replyAt->getTimestamp());
same(false, $followups->reply($signedEvent, $replyAt)['duplicate'], 'CRM-03 accepts the signed provider reply');
same(true, $followups->reply($signedEvent, $replyAt)['duplicate'], 'CRM-03 replays the same event receipt');
rejects(409, fn () => $followups->reply(array_replace($message, ['reference' => 'changed']), $replyAt), 'Same event ID cannot alias a response');
$timeline = $view()['followups']['items'][0];
same(['takeover', 'delivered', 'cancelled', 1, 1], [$timeline['state'], $timeline['steps'][0]['state'], $timeline['steps'][1]['state'],
    $timeline['steps'][0]['reply_count'], count($timeline['tasks'])], 'CRM-03 one takeover task and no pending second email');
same([], $followups->advance($manager, $company, $sendAt->modify('+3 days'), $gateway)['items'], 'CRM-03 later advance cannot claim cancelled steps');
same(1, count($sent), 'CRM-03 provider saw one unique send');

$snapshot = $timeline['forecast_minor'];
$write('retention.follow', ['id' => $renewal, 'version' => 1, 'follow_up' => '2027-05-15', 'reason' => '人工校准', 'forecast' => '2000'], $owner);
$set = $write('agreement.propose', ['id' => $fixture['agreement'], 'version' => 1, 'amount' => '1950', 'starts_on' => '2027-05-29',
    'ends_on' => '2028-05-28', 'service_level' => 'priority', 'terms' => '续约服务', 'reason' => '续签下一年']);
$at('2027-05-11 08:00:00');
$write('agreement.decide', ['id' => $fixture['agreement'], 'version' => $set['version'], 'decision' => 'signed',
    'reason' => '确认签署', 'evidence_ref' => 'SIGNED-RENEWAL'], $owner);
same('contract_renewed_early', $rules->preview($manager, $company, 'retention', 1, 0, $frozen)['items'][0]['reason'],
    'A signed successor suppresses the old term before manual closure');
$write('retention.close', ['id' => $renewal, 'version' => 2, 'outcome' => 'renewed',
    'signed_agreement_id' => $fixture['agreement'], 'reason' => '关联已签业务来源'], $owner);
$signed = $view();
same([195000, $fixture['agreement'], 2, $snapshot, 'FUP-FIRST', 'closed'], [$signed['signed_minor'], $signed['signed_agreement_id'],
    $signed['signed_revision'], $signed['followups']['items'][0]['forecast_minor'], $signed['followups']['items'][0]['steps'][0]['provider_ref'],
    $signed['followups']['items'][0]['state']], 'CRM-05 signed contract readback preserves forecast and timeline');
same('2027-05-29', $signed['signed_contract']['starts_on'], 'CRM-05 shows source version effective date');
same(195000, (int) $queries->read($owner, $company, 'retention', ['month' => '2027-05'])['summary'][0]['signed_minor'], 'CRM-05 aggregates the same amount');
$attribution = (new SubscriptionRenewals($db))->board($owner, $company, '2027-05', PHP_INT_MAX, true)['followup_attribution'][0];
same([1, 195000], [$attribution['cases'], (int) $attribution['signed_minor']], 'CRM-05 counts a linked case once after a touch preceding signature');
same(true, $signed['followups']['items'][0]['tasks'][0]['closed_at'] !== null, 'Closing a renewal closes its takeover task');

rejects(404, fn () => $queries->read($admin, $other, 'retention', ['id' => $renewal]), 'CRM-06 case and timeline are scoped');
same([], $followups->advance($admin, $other, $sendAt, $gateway)['items'], 'CRM-06 unrelated company has no deliverable job');
$foreignSettings = array_replace($settings, ['plan_ids' => [$foreign['open']['plan_id']]]);
$write('followup.rule-save', ['code' => 'regional', 'version' => 0, 'settings' => $foreignSettings], scope: $other);
$write('followup.rule-decide', ['code' => 'regional', 'version' => 1, 'decision' => 'publish'], scope: $other);
$priorOptOut = $followups->scan($admin, $other, 0, $frozen)['items'][0];
same($external, $priorOptOut['subscription_id'], 'A company rule only reaches its own eligible subscription');
$contacts->permission($admin, $other, $foreign['payer'], $separate['id'], 2, array_replace($permission, ['allowed' => false]));
$blocked = $followups->advance($admin, $other, $sendAt, $gateway)['items'][0];
same(['cancelled', 'email_permission_missing', 1], [$blocked['state'], $blocked['reason'], count($sent)],
    'CRM-06 late opt-out is rechecked before the first provider request');
$credit = $write('billing.credit', ['id' => $main, 'usage_id' => $early['usage_id'], 'units' => 5,
    'reason' => '冲销重复用量', 'evidence' => 'FUP-CREDIT']);
same(true, $credit['credit_id'] > 0, 'CRM-06 credit transaction still works');
same($bills[$main]['2027-03']['total_minor'], $queries->read($admin, $company, 'statement', ['id' => $bills[$main]['2027-03']['statement_id']])['total_minor'],
    'CRM-06 adjustment preserves the locked statement');
done('CRM-01–06 renewal follow-ups');

if ($browserPath = getenv('CRM_TEST_RENEWAL_BROWSER_FIXTURE')) {
    file_put_contents($browserPath, Input::json([
        'company' => $company, 'renewal' => $renewal, 'plan' => $open['plan_id'], 'sequence' => $sequence,
        'manager' => $manager->user()['email'], 'owner' => $owner->user()['email'], 'password' => $password,
    ]));
}
