<?php

declare(strict_types=1);

use CustomerSuite\Access;
use CustomerSuite\Accounts;
use CustomerSuite\BatchJobs;
use CustomerSuite\Contacts;
use CustomerSuite\Identity;
use CustomerSuite\Input;
use CustomerSuite\Opportunities;
use CustomerSuite\Operations;

require __DIR__ . '/bootstrap.php';

final class WorkbenchClient
{
    private ?string $cookie = null;
    public string $csrf = '';

    public function __construct(private readonly string $base)
    {
    }

    public function call(string $path, string $method = 'GET', ?string $body = null, array $headers = []): array
    {
        if ($this->cookie !== null) {
            $headers[] = 'Cookie: ' . $this->cookie;
        }
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => $headers, 'content' => $body ?? '',
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10,
        ]]);
        $result = file_get_contents($this->base . $path, false, $context);
        if ($result === false || empty($http_response_header)) {
            throw new RuntimeException('Could not read HTTP response for ' . $path);
        }
        foreach ($http_response_header as $header) {
            if (preg_match('/^Set-Cookie:\s*(crm_session=[^;]+)/i', $header, $values)) {
                $this->cookie = $values[1];
            }
        }
        return ['code' => (int) explode(' ', $http_response_header[0])[1], 'body' => $result, 'headers' => $http_response_header];
    }

    public function login(string $email, string $password): void
    {
        $path = '/api.php?resource=session';
        $initial = json_decode($this->call($path)['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->csrf = $initial['csrf'];
        $result = $this->json($path, ['email' => $email, 'password' => $password]);
        same(200, $result['code'], 'Session login over HTTP.');
        $this->csrf = json_decode($result['body'], true, 512, JSON_THROW_ON_ERROR)['csrf'];
    }

    public function json(string $path, array $payload, ?string $key = null): array
    {
        $headers = ['Content-Type: application/json', 'X-CSRF-Token: ' . $this->csrf];
        if ($key !== null) {
            $headers[] = 'Idempotency-Key: ' . $key;
        }
        return $this->call($path, 'POST', Input::json($payload), $headers);
    }

    public function sendFormAndDisconnect(string $path, string $body): void
    {
        $host = substr($this->base, strlen('http://'));
        $wire = "POST $path HTTP/1.1\r\nHost: $host\r\nCookie: $this->cookie\r\nConnection: close\r\n"
            . "Content-Type: application/x-www-form-urlencoded\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;
        $socket = stream_socket_client('tcp://' . $host, $number, $error, 5);
        if ($socket === false) {
            throw new RuntimeException('Could not open loopback socket: ' . $error);
        }
        try {
            for ($sent = 0; $sent < strlen($wire); $sent += $size) {
                $size = fwrite($socket, substr($wire, $sent));
                if (!$size) {
                    throw new RuntimeException('Could not send complete workbench request.');
                }
            }
        } finally {
            fclose($socket);
        }
    }

    public function upload(string $path, array $fields, string $fileName, string $fileBytes): array
    {
        $boundary = 'CrmTest-' . bin2hex(random_bytes(12));
        $body = '';
        foreach ($fields as $key => $value) {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$key\"\r\n\r\n$value\r\n";
        }
        $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"evidence_upload\"; filename=\"$fileName\"\r\n"
            . "Content-Type: text/plain\r\n\r\n$fileBytes\r\n--$boundary--\r\n";
        return $this->call($path, 'POST', $body, ['Content-Type: multipart/form-data; boundary=' . $boundary]);
    }
}

$base = getenv('CRM_TEST_URL') ?: '';
if (!preg_match('~^http://127\.0\.0\.1:[0-9]{2,5}$~D', $base)) {
    throw new RuntimeException('Set CRM_TEST_URL to the local disposable web server.');
}
$tag = bin2hex(random_bytes(5));
$identity = new Identity($db);
$password = 'Test-only-' . bin2hex(random_bytes(16));
$adminRow = $db->row('SELECT id FROM users WHERE is_admin = 1 LIMIT 1');
$admin = new Access($db, $adminRow ? (int) $adminRow['id'] : $identity->bootstrap('管理员', $tag . '@example.test', $password));
$email = $tag . '.seller@example.test';
$seller = $identity->addUser($admin, '测试工作台销售', $email, $password);
$a = $identity->addCompany($admin, 'A-HTTP-' . $tag, '第一分公司工作台');
$b = $identity->addCompany($admin, 'B-HTTP-' . $tag, '第二分公司工作台');
$identity->membership($admin, $a, $seller, 'sales', true);
$actor = new Access($db, $seller);
$accounts = new Accounts($db);
$contactAccount = $accounts->create($actor, $a, ['name' => '合成联系人公司']);
$sisterAccount = $accounts->create($admin, $b, ['name' => '另一分公司私有合同客户']);
$contacts = new Contacts($db);
$contact = $contacts->save($actor, $a, $contactAccount['id'], ['name' => '=1+1', 'job_title' => '采购人员', 'email' => 'peer@example.test']);
$permission = ['purpose' => 'export', 'channel' => 'email', 'allowed' => true, 'evidence' => 'DOC-A1'];
$contacts->permission($actor, $a, $contactAccount['id'], $contact['id'], 1, $permission);

$client = new WorkbenchClient($base);
same('{"status":"ready"}', $client->call('/health.php')['body'], 'Web health verifies all migrations.');
same(401, $client->call('/api.php?resource=accounts&company=' . $a)['code'], 'Anonymous cannot view company data.');
$loginPage = $client->call('/');
same(true, str_contains($loginPage['body'], '登录客户运营工作台'), 'Logged-out workbench renders the login form.');
same(true, in_array('X-Frame-Options: DENY', $loginPage['headers'], true), 'Workbench includes framing protection.');
$client->login($email, $password);
$path = '/?company=' . $a . '&view=accounts';
$page = $client->call($path);
same(200, $page['code'], 'Customer workbench opens under assigned company.');
same(true, str_contains($page['body'], '第一分公司工作台'), 'Workbench displays current company.');
same(false, str_contains($page['body'], '第二分公司工作台'), 'Company selector excludes unrelated company.');
same(false, str_contains($page['body'], '组织与权限'), 'Seller does not see admin area.');
same(true, str_contains($page['body'], '合成联系人公司'), 'List shows durable assigned records.');
same(404, $client->call('/?company=' . $b . '&view=accounts')['code'], 'Sibling company workbench is denied.');
same(404, $client->call('/api.php?resource=accounts&company=' . $a . '&id=' . $sisterAccount['id'])['code'], 'Sibling account ID is denied in current scope.');

$requestKey = 'web-lost-reply-' . $tag;
$body = http_build_query([
    'action' => 'account.create', 'csrf' => $client->csrf, 'request_key' => $requestKey,
    'data' => ['name' => '回执复查客户'],
]);
$client->sendFormAndDisconnect($path, $body);
for ($attempt = 0; $attempt < 60; $attempt++) {
    if ($db->row('SELECT 1 FROM operation_receipts WHERE company_id = ? AND actor_id = ? AND request_key = ? AND response IS NOT NULL',
        [$a, $seller, $requestKey])) {
        break;
    }
    usleep(50000);
}
$receipt = $client->call('/api.php?resource=receipts&company=' . $a . '&key=' . $requestKey);
same(200, $receipt['code'], 'Query by request ID recovers committed result.');
$id = json_decode($receipt['body'], true, 512, JSON_THROW_ON_ERROR)['result']['id'];
$repeat = $client->json('/api.php?company=' . $a, ['action' => 'account.create', 'data' => ['name' => '回执复查客户']], $requestKey);
same(200, $repeat['code'], 'ERP-style retry works through the CRM JSON endpoint.');
$replay = json_decode($repeat['body'], true, 512, JSON_THROW_ON_ERROR);
same(true, $replay['replayed'], 'The JSON retry reuses a form operation receipt.');
same($id, $replay['result']['id'], 'Form and JSON endpoints return the same CRM object ID.');
same(1, (int) $db->row('SELECT COUNT(*) AS n FROM accounts WHERE company_id = ? AND name = ?', [$a, '回执复查客户'])['n'],
    'Both HTTP requests create exactly one account.');
same(409, $client->json('/api.php?company=' . $a, ['action' => 'account.create', 'data' => ['name' => '请求内容变化']], $requestKey)['code'],
    'Reusing the same request ID with changed data is rejected.');
same(403, $client->call('/api.php?company=' . $a, 'POST', '{}', ['Content-Type: application/json'])['code'], 'Missing CSRF is denied.');
same(405, $client->call('/api.php?company=' . $a, 'PUT')['code'], 'Unsupported mutation method denied.');

$export = '/export.php?company=' . $a . '&account=' . $contactAccount['id'] . '&channel=email';
$before = $client->call($export);
same(200, $before['code'], 'Authorized contacts CSV downloads.');
same(true, str_contains($before['body'], 'peer@example.test'), 'Consented address is present.');
same(true, str_contains($before['body'], "'=1+1"), 'CSV neutralizes formula interpretation.');
$contacts->permission($actor, $a, $contactAccount['id'], $contact['id'], 2, array_replace($permission, ['allowed' => false]));
same(false, str_contains($client->call($export)['body'], 'peer@example.test'), 'CSV rechecks consent when generated.');
same(404, $client->call('/export.php?company=' . $b . '&account=' . $sisterAccount['id'] . '&channel=email')['code'],
    'Contact CSV cannot cross company boundary.');

$opportunities = new Opportunities($db);
$today = gmdate('Y-m-d');
$tomorrow = gmdate('Y-m-d', time() + 86400);
$nextMonth = gmdate('Y-m-d', time() + 30 * 86400);
$opp = $opportunities->create($actor, $a, ['account_id' => $contactAccount['id'], 'title' => '设备维护报价',
    'currency' => 'CNY', 'amount' => '2400.00', 'expected_close' => $nextMonth]);
$opportunities->move($actor, $a, $opp['id'], 1, ['stage' => 'qualified', 'decision_contact_id' => $contact['id']]);
$opportunities->updateProducts($actor, $a, $opp['id'], 2, [[
    'product_code' => 'MAINT', 'product_version' => '1.0', 'description' => '维护服务', 'quantity' => 2, 'unit_price' => '1200.00',
]]);
$opportunities->move($actor, $a, $opp['id'], 3, ['stage' => 'proposal']);
$opportunityPath = '/?company=' . $a . '&view=opportunities&id=' . $opp['id'];
same(true, str_contains($client->call($opportunityPath)['body'], '草拟报价'), 'Opportunity screen provides quote form.');
$newQuote = $client->call($opportunityPath, 'POST', http_build_query([
    'action' => 'quote.prepare', 'csrf' => $client->csrf, 'request_key' => 'quote-' . $tag,
    'data' => ['opportunity_id' => $opp['id'], 'opportunity_version' => 4, 'discount_bps' => 0, 'expires_on' => $tomorrow, 'terms' => '维护服务条款'],
]), ['Content-Type: application/x-www-form-urlencoded']);
same(303, $newQuote['code'], 'Workbench form saves quote through shared operations.');
$quote = $db->row('SELECT id FROM quotes WHERE company_id = ? AND opportunity_id = ?', [$a, $opp['id']]);
$quotePath = '/?company=' . $a . '&view=quotes&id=' . $quote['id'];
same(true, str_contains($client->call($quotePath)['body'], '提交折扣审批'), 'Quote view renders product snapshot and approval form.');
$api = '/api.php?company=' . $a;
same(200, $client->json($api, ['action' => 'quote.submit', 'data' => $quote + ['version' => 1]], 'submit-' . $tag)['code'], 'Quote can pass normal authorization over the JSON API.');
same(true, str_contains($client->call($quotePath)['body'], 'data[allocations][0][reference_no]'), 'Approved quote shows nested HTML signing fields.');
$signed = $client->call($quotePath, 'POST', http_build_query([
    'action' => 'agreement.sign', 'csrf' => $client->csrf, 'request_key' => 'sign-' . $tag,
    'data' => $quote + ['version' => 2, 'scope' => 'single', 'allocations' => [[
        'company_id' => $a, 'account_id' => $contactAccount['id'], 'reference_no' => 'SIGNED-' . $tag, 'amount' => '2400.00',
        'starts_on' => $today, 'ends_on' => $nextMonth, 'service_level' => 'standard', 'evidence_ref' => 'EVIDENCE-' . $tag,
    ]]],
]), ['Content-Type: application/x-www-form-urlencoded']);
same(303, $signed['code'], 'Nested HTML form issues a single-company agreement.');
$agreement = $db->row('SELECT id FROM agreements WHERE company_id = ? AND quote_id = ?', [$a, $quote['id']]);
same(true, str_contains($client->call($quotePath)['body'], '签约合同'), 'Signed quote links to the authorized legal contract.');
$contractPage = $client->call('/?company=' . $a . '&view=agreements&id=' . $agreement['id']);
same(200, $contractPage['code'], 'Contract detail responds successfully.');
same(true, str_contains($contractPage['body'], 'EVIDENCE-' . $tag), 'Contract detail renders archived signing reference.');
$deliveryEmail = $tag . '.delivery@example.test';
$deliveryId = $identity->addUser($admin, '测试工作台实施', $deliveryEmail, $password);
$identity->membership($admin, $a, $deliveryId, 'delivery', true);
$delivery = new Access($db, $deliveryId);
$ops = new Operations($db);
require __DIR__ . '/lead-filters-http.php';
$opened = $ops->execute($actor, $a, 'handover.open', 'handover-' . $tag, [
    'agreement_id' => $agreement['id'], 'agreement_version' => 1, 'agreement_revision' => 1, 'owner_id' => $deliveryId,
    'contact_id' => $contact['id'], 'scope' => '维护服务培训与文档交付',
])['result'];
$work = ['id' => $opened['id']];
$ops->execute($actor, $a, 'handover.confirm', 'sales-scope-' . $tag, $work + ['version' => 1, 'side' => 'sales']);
$ops->execute($delivery, $a, 'handover.confirm', 'delivery-scope-' . $tag, $work + ['version' => 2, 'side' => 'delivery']);
$milestone = $ops->execute($delivery, $a, 'handover.milestone.add', 'add-milestone-' . $tag,
    $work + ['version' => 3, 'title' => '客户资料交接', 'due_on' => $tomorrow])['result'];
$deliveryClient = new WorkbenchClient($base);
$deliveryClient->login($deliveryEmail, $password);
$handoverPath = '/?company=' . $a . '&view=handovers&id=' . $work['id'];
$handoverVersion = $milestone['version'];
require __DIR__ . '/handover-schedule-http.php';
$completed = $ops->execute($delivery, $a, 'handover.milestone.complete', 'complete-milestone-' . $tag,
    $work + ['version' => $handoverVersion, 'milestone_id' => $milestone['milestone_id']])['result'];
same(true, str_contains($deliveryClient->call($handoverPath)['body'], 'enctype="multipart/form-data"'), 'Assigned implementer sees real attachment form.');
$confirmationAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
$fileBytes = "Sample signed handover receipt.\r\n";
$uploaded = $deliveryClient->upload($handoverPath, [
    'action' => 'handover.accept', 'csrf' => $deliveryClient->csrf, 'request_key' => 'accept-upload-' . $tag,
    'data[id]' => $work['id'], 'data[version]' => $completed['version'], 'data[agreement_revision]' => 1, 'data[contact_id]' => $contact['id'],
    'data[confirmed_at]' => $confirmationAt, 'data[evidence_reference]' => 'CUSTOMER-HTTP-ACCEPT',
], 'signed-handover.txt', $fileBytes);
same(303, $uploaded['code'], 'Multipart browser upload preserves the signed handover evidence.');
same(true, str_contains($deliveryClient->call($handoverPath)['body'], '下载 signed-handover.txt'), 'Accepted workbench record exposes the attachment link.');
$download = $deliveryClient->call('/download.php?company=' . $a . '&handover=' . $work['id']);
same(200, $download['code'], 'Assigned implementer can download their evidence.');
same($fileBytes, $download['body'], 'Download returns exactly the uploaded bytes.');
same(true, in_array('Content-Digest: sha-256=:' . base64_encode(hash('sha256', $fileBytes, true)) . ':', $download['headers'], true),
    'Response carries digest of archived evidence.');
same(404, $client->call('/download.php?company=' . $b . '&handover=' . $work['id'])['code'], 'Evidence HTTP route denies cross-company download.');
$serviceEmail = $tag . '.service@example.test';
$serviceId = $identity->addUser($admin, '测试工作台服务人员', $serviceEmail, $password);
$identity->membership($admin, $a, $serviceId, 'service', true);
$ops->execute($admin, $a, 'service.grant', 'grant-ticket-' . $tag,
    ['agreement_id' => $agreement['id'], 'user_id' => $serviceId, 'allowed' => true]);
$serviceClient = new WorkbenchClient($base);
$serviceClient->login($serviceEmail, $password);
$ticketPath = '/?company=' . $a . '&view=tickets&state=review';
$servicePage = $serviceClient->call($ticketPath);
same(200, $servicePage['code'], 'Ticket workbench and review filter render for service user.');
same(false, str_contains($servicePage['body'], '服务设置'), 'Service user cannot access manager setting link.');
same(404, $serviceClient->call('/?company=' . $a . '&view=service-settings')['code'], 'Settings URL also checks manager permission.');
$receive = $serviceClient->call($ticketPath, 'POST', http_build_query([
    'action' => 'ticket.receive', 'csrf' => $serviceClient->csrf, 'request_key' => 'ticket-' . $tag,
    'data' => ['agreement_id' => $agreement['id'], 'category' => 'incident', 'priority' => 'P2', 'title' => '生效前的支持请求',
        'description' => '预先确认服务账号和工单入口', 'source' => 'test-http', 'external_id' => 'EVENT-' . $tag,
        'occurred_at' => gmdate('Y-m-d', time() - 86400) . 'T23:59:00Z'],
]), ['Content-Type: application/x-www-form-urlencoded']);
same(303, $receive['code'], 'Service staff can record an out-of-coverage ticket through HTML.');
$reviewPage = $serviceClient->call($ticketPath);
same(true, str_contains($reviewPage['body'], '生效前的支持请求'), 'Preserved ticket appears in qualification review worklist.');
same(true, str_contains($reviewPage['body'], '合同尚未生效'), 'Worklist shows ineligibility reason in Chinese.');
$ticket = $db->row('SELECT id FROM service_tickets WHERE company_id = ? AND agreement_id = ?', [$a, $agreement['id']]);
$ticketDetailPath = '/?company=' . $a . '&view=tickets&id=' . $ticket['id'];
$waitingForReview = $serviceClient->call($ticketDetailPath);
same(200, $waitingForReview['code'], 'Scoped service ticket detail renders source and contract.');
same(true, str_contains($waitingForReview['body'], '此工单尚未启动服务时钟。'), 'Ticket overview explains why there are no clocks before approval.');
same(404, $serviceClient->call('/?company=' . $b . '&view=tickets&id=' . $ticket['id'])['code'], 'Ticket page denies sibling company access.');
$identity->membership($admin, $a, $seller, 'manager', true);
$client->login($email, $password);
same(true, str_contains($client->call('/?company=' . $a . '&view=service-settings')['body'], '登记工作日历版本'), 'Manager can open versioned service configuration.');
same(true, str_contains($client->call($ticketDetailPath)['body'], '复核服务资格'), 'Manager sees eligibility decision form.');

$calendar = $ops->execute($admin, $a, 'service.calendar', 'clock-calendar-' . $tag,
    ['code' => 'CLOCK-WORK', 'name' => '全天工作台', 'timezone' => 'UTC',
        'week' => array_fill_keys(range(1, 7), [['00:00', '23:59']]), 'exceptions' => []])['result'];
$limits = ['P1' => ['response' => 15, 'resolution' => 60], 'P2' => ['response' => 30, 'resolution' => 120],
    'P3' => ['response' => 90, 'resolution' => 360], 'P4' => ['response' => 120, 'resolution' => 480]];
$ops->execute($admin, $a, 'service.policy', 'clock-policy-' . $tag,
    ['service_level' => 'standard', 'calendar_id' => $calendar['id'], 'effective_from' => $today . 'T00:00:00Z',
        'limits' => $limits, 'pause_for_customer' => true]);
$queue = $ops->execute($admin, $a, 'service.queue', 'clock-queue-' . $tag, ['code' => 'CLOCK', 'name' => '服务时钟测试'])['result'];
$ops->execute($admin, $a, 'service.route', 'clock-route-' . $tag, ['category' => 'incident', 'queue_id' => $queue['id']]);
$approved = $client->call($ticketDetailPath, 'POST', http_build_query([
    'action' => 'ticket.review', 'csrf' => $client->csrf, 'request_key' => 'approve-ticket-' . $tag,
    'data' => ['id' => $ticket['id'], 'version' => 1, 'decision' => 'recheck', 'reason' => '合同已生效并启用工作时钟'],
]), ['Content-Type: application/x-www-form-urlencoded']);
same(303, $approved['code'], 'Manager rechecks the covered ticket through the normal workbench.');
$runningClocks = $serviceClient->call($ticketDetailPath)['body'];
same(2, substr_count($runningClocks, 'class="ticket-clock" data-state="running"'), 'Both clocks run in the ticket overview.');
same(false, str_contains($runningClocks, '暂停原因'), 'There is no pause reason while both clocks run.');
if ($evidence = getenv('CRM_TEST_SLA_BROWSER_EVIDENCE')) {
    $browser = proc_open(['python', '-B', __DIR__ . '/ticket-clock-browser.py', $evidence],
        [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, dirname(__DIR__),
        getenv() + ['CRM_BROWSER_EMAIL' => $serviceEmail, 'CRM_BROWSER_PASSWORD' => $password,
            'CRM_BROWSER_TICKET_PATH' => $ticketDetailPath]);
    same(true, is_resource($browser), 'Start ticket clocks browser check.');
    same(0, proc_close($browser), 'Service clocks and pause reason remain visible while handling a ticket at both widths.');
}

$successEmail = $tag . '.success@example.test';
$successId = $identity->addUser($admin, '测试工作台客户成功', $successEmail, $password);
$identity->membership($admin, $a, $successId, 'success', true);
$contractSuccessPath = '/?company=' . $a . '&view=success-contracts&id=' . $agreement['id'];
$outreachPath = '/?company=' . $a . '&view=renewals';
$successClient = new WorkbenchClient($base);
$successClient->login($successEmail, $password);
same(404, $successClient->call($contractSuccessPath)['code'], 'Unassigned customer success user cannot open contract details.');
$assigned = $client->call($contractSuccessPath, 'POST', http_build_query([
    'action' => 'success.assign', 'csrf' => $client->csrf, 'request_key' => 'success-assign-' . $tag,
    'data' => ['agreement_id' => $agreement['id'], 'agreement_version' => 1, 'assignment_version' => '',
        'owner_id' => $successId, 'reason' => '客户服务到期跟进'],
]), ['Content-Type: application/x-www-form-urlencoded']);
same(303, $assigned['code'], 'Manager assigns contract through HTML form.');
$visible = $successClient->call($contractSuccessPath);
same(200, $visible['code'], 'Assigned customer success contract details render.');
same(true, str_contains($visible['body'], '采集健康度快照'), 'Customer success owner sees health capture form.');
$captured = $successClient->json($api, ['action' => 'success.health', 'data' => ['agreement_id' => $agreement['id']]], 'health-' . $tag);
same(200, $captured['code'], 'Health snapshot created through authorized JSON request.');
$snapshot = json_decode($captured['body'], true, 16, JSON_THROW_ON_ERROR)['result']['id'];
same(true, str_contains($successClient->call($contractSuccessPath . '&snapshot=' . $snapshot)['body'], '评分模型 v1'),
    'Historical score opens its recorded source versions and deductions.');
same(false, str_contains($successClient->call($outreachPath)['body'], 'value="renewal.scan"'), 'Only manager sees organization-wide scan form.');
$scan = $client->json($api, ['action' => 'renewal.scan', 'data' => ['window_days' => 31]], 'scan-' . $tag);
same(200, $scan['code'], 'Renewal scan runs over JSON endpoint.');
$renewal = json_decode($scan['body'], true, 16, JSON_THROW_ON_ERROR)['result']['items'][0];
$renewalPath = $outreachPath . '&id=' . $renewal['id'];
$renderedRenewal = $successClient->call($renewalPath);
same(200, $renderedRenewal['code'], 'Renewal detail renders in browser.');
same(true, str_contains($renderedRenewal['body'], '登记流失原因'), 'Renewal offers an outcome form.');
same(false, str_contains($renderedRenewal['body'], 'peer@example.test'), 'Destination is not exposed in renewal HTML.');
$queued = $successClient->call($renewalPath, 'POST', http_build_query([
    'action' => 'outreach.queue', 'csrf' => $successClient->csrf, 'request_key' => 'queue-' . $tag,
    'data' => ['id' => $renewal['id'], 'version' => $renewal['version'], 'contact_id' => $contact['id'],
        'channel' => 'email', 'message' => '续约资料已准备。'],
]), ['Content-Type: application/x-www-form-urlencoded']);
same(303, $queued['code'], 'Outreach form records requested intent.');
same(true, str_contains($successClient->call($renewalPath)['body'], '该渠道缺少客户成功触达授权'), 'Consent rejection is persisted and visible.');
same(404, $serviceClient->call($renewalPath)['code'], 'Service-only role cannot access customer success details.');

$batchPath = '/?company=' . $a . '&view=batches';
$job = $db->row('SELECT id,version FROM outreach_jobs WHERE company_id = ? AND renewal_id = ?', [$a, $renewal['id']]);
$selection = $job['id'] . ':' . $job['version'];
$startBatchPage = $successClient->call($batchPath);
same(200, $startBatchPage['code'], 'Customer success can open scoped batch workbench.');
same(true, str_contains($startBatchPage['body'], 'name="data[items][]" value="' . $selection . '"'), 'Workbench renders selected record and its version together.');
same(404, $serviceClient->call($batchPath)['code'], 'Service role cannot access the batch workbench.');
$createdBatch = $successClient->call($batchPath, 'POST', http_build_query([
    'action' => 'batch.create', 'csrf' => $successClient->csrf, 'request_key' => 'batch-' . $tag,
    'data' => ['kind' => 'outreach.process', 'items' => [$selection]],
]), ['Content-Type: application/x-www-form-urlencoded']);
same(303, $createdBatch['code'], 'Selected outreach jobs are submitted through the HTML form.');
$savedBatch = $successClient->call('/api.php?resource=receipts&company=' . $a . '&key=batch-' . $tag);
$batchId = json_decode($savedBatch['body'], true, flags: JSON_THROW_ON_ERROR)['result']['id'];
$batchDetail = $batchPath . '&id=' . $batchId;
same(true, in_array('Location: ' . $batchDetail, $createdBatch['headers'], true), 'Successful submission redirects directly to the resumable task.');
same(true, str_contains($successClient->call($batchDetail)['body'], '待处理 1'), 'Task shows an unstarted item before the worker runs.');
(new BatchJobs($db))->run($actor, $a, 1, $batchId);
$settledBatch = $successClient->call($batchDetail);
same(true, str_contains($settledBatch['body'], '#outreach-' . $job['id']), 'Batch displays a deep link to the selected outreach record.');
same(true, str_contains($successClient->call($renewalPath)['body'], 'id="outreach-' . $job['id'] . '"'), 'Deep link resolves to the matching record on the renewal page.');
same(true, str_contains($settledBatch['body'], '该渠道缺少客户成功触达授权'), 'Batch preserves the gate rejection reason.');
same(false, str_contains($settledBatch['body'], 'value="batch.retry"'), 'Business rejection does not offer a blind replay.');

$branch = $identity->addCompany($admin, 'R-HTTP-' . $tag, '报表子公司独立数据', $a);
$branchAccount = $accounts->create($admin, $branch, ['name' => '子公司独立数据客户']);
$opportunities->create($admin, $branch, ['account_id' => $branchAccount['id'], 'title' => '绝不出现在旧公司 CSV',
    'currency' => 'CNY', 'amount' => '2500', 'expected_close' => $nextMonth]);
$reportsPath = '/?company=' . $a . '&view=reports';
same(true, str_contains($client->call($reportsPath)['body'], 'value="report.fx"'), 'Manager can register the rate book in the workbench.');
$rateResponse = $client->json($api, ['action' => 'report.fx',
    'data' => ['rate_date' => gmdate('Y-m-d'), 'source' => '合成汇率', 'rates' => []]], 'rates-' . $tag);
same(200, $rateResponse['code'], 'Rate version created through HTTP.');
$rate = json_decode($rateResponse['body'], true, 16, JSON_THROW_ON_ERROR)['result'];
$report = $ops->execute($admin, $a, 'report.capture', 'report-' . $tag,
    ['label' => '总部报告', 'fx_set_id' => $rate['id'], 'company_ids' => [$a, $branch]])['result'];
$reportPath = $reportsPath . '&id=' . $report['id'];
$csvPath = '/export.php?company=' . $a . '&report=' . $report['id'];
same(true, str_contains($client->call($reportPath)['body'], '导出当前范围 CSV'), 'Report page links the scoped CSV.');
same(false, str_contains($client->call($reportPath)['body'], '绝不出现在旧公司 CSV'), 'Manager with no subsidiary role does not see its report row.');
same(404, $client->call($csvPath . '&scope_company=' . $branch)['code'], 'Unauthorized branch filter returns no CSV file.');
$browserReport = $client->call($reportPath . '&scope_company=' . $a . '&funnel_stage=proposal');
same(200, $browserReport['code'], 'Authorized stage drill opens in the workbench.');
same(true, str_contains($browserReport['body'], '漏斗阶段 曾报价'), 'Workbench identifies the applied funnel facet.');
same(404, $client->call($reportPath . '&scope_company=' . $branch . '&funnel_stage=entered')['code'], 'Stage filter cannot widen the authorized scope.');
$stageCsv = $client->call($csvPath . '&scope_company=' . $a . '&funnel_stage=proposal');
same(200, $stageCsv['code'], 'Scoped stage export is available.');
same(true, str_contains($stageCsv['body'], '设备维护报价'), 'Scoped stage export retains the linked opportunity.');
same(false, str_contains($stageCsv['body'], 'SIGNED-' . $tag), 'Scoped funnel export excludes contracts.');
$frozenForecast = $ops->execute($admin, $a, 'forecast.capture', 'forecast-' . $tag,
    ['label' => '回归预测周期', 'period_start' => $tomorrow, 'period_end' => $nextMonth])['result'];
$forecastPath = '/?company=' . $a . '&view=forecasts&id=' . $frozenForecast['id'];
$forecastPage = $client->call($forecastPath);
same(200, $forecastPage['code'], 'Forecast detail opens with the real frozen snapshot.');
same(true, str_contains($forecastPage['body'], 'datetime="' . $tomorrow . '"'), 'Forecast shows the saved inclusive start date.');
same(true, str_contains($forecastPage['body'], 'datetime="' . $nextMonth . '"'), 'Forecast shows the saved inclusive end date.');
if ($browserEvidence = getenv('CRM_TEST_REPORT_BROWSER_EVIDENCE')) {
    $launch = proc_open(['node', __DIR__ . '/report-funnel-browser.cjs', $browserEvidence],
        [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $browserPipes, __DIR__, getenv() + [
            'CRM_BROWSER_EMAIL' => $email, 'CRM_BROWSER_PASSWORD' => $password, 'CRM_BROWSER_REPORT_PATH' => $reportPath,
            'CRM_BROWSER_FORECAST_PATH' => $forecastPath, 'CRM_BROWSER_COMPANY' => (string) $a,
            'CRM_BROWSER_PERIOD_START' => $tomorrow, 'CRM_BROWSER_PERIOD_END' => $nextMonth,
        ]);
    same(true, is_resource($launch), 'Chrome report proof launches.');
    fclose($browserPipes[0]);
    same(0, proc_close($launch), 'Desktop and phone confirm report counts, amounts and precise drill-down.');
}

$reviewLeadEmail = 'approver-lead-' . $tag . '@example.test';
$reviewPeerEmail = 'approver-peer-' . $tag . '@example.test';
$reviewLeadId = $identity->addUser($admin, '独立审批主管', $reviewLeadEmail, $password);
$reviewPeerId = $identity->addUser($admin, '本公司代办人', $reviewPeerEmail, $password);
$identity->membership($admin, $a, $reviewLeadId, 'manager', true);
$identity->membership($admin, $a, $reviewPeerId, 'approver', true);
$contractPath = '/?company=' . $a . '&view=agreements&id=' . $agreement['id'];
$proposal = $client->json($api, ['action' => 'agreement.propose', 'data' => $agreement + ['version' => 1, 'amount' => '2500.00',
    'starts_on' => $tomorrow, 'ends_on' => $nextMonth, 'service_level' => 'standard', 'terms' => '第 2 版待复核条款', 'reason' => '复核新版维护条款']], 'amend-' . $tag);
same(200, $proposal['code'], 'Seller submits a revision for independent review.');
$leadClient = new WorkbenchClient($base);
$leadClient->login($reviewLeadEmail, $password);
$originalContract = $leadClient->call($contractPath);
same(true, str_contains($originalContract['body'], '打开待复核的补充协议'), 'The active revision links to the pending revision.');
same(false, str_contains($originalContract['body'], 'value="agreement.decide"'), 'The old terms do not expose a form for deciding the newer revision.');
$pendingPath = $contractPath . '&revision=2';
$pendingPage = $leadClient->call($pendingPath);
same(true, str_contains($pendingPage['body'], '第 2 版待复核条款'), 'The approval form is presented alongside the pending terms.');
same(true, str_contains($pendingPage['body'], '本公司代办人'), 'The active same-company approver appears in the delegation selector.');
same(false, str_contains($pendingPage['body'], $reviewPeerEmail), 'Approver email addresses stay out of the delegation form.');
$assign = $leadClient->call($pendingPath, 'POST', http_build_query([
    'action' => 'review.assign', 'csrf' => $leadClient->csrf, 'request_key' => 'review-assign-' . $tag,
    'data' => $agreement + ['version' => 2, 'kind' => 'agreement', 'delegate_id' => $reviewPeerId, 'hours' => 2],
]), ['Content-Type: application/x-www-form-urlencoded']);
same(303, $assign['code'], 'The revision-bound assignment is submitted from the actual workbench.');
same(true, in_array('Location: ' . $pendingPath, $assign['headers'], true), 'The post-redirect keeps the reviewed revision.');
$peerClient = new WorkbenchClient($base);
$peerClient->login($reviewPeerEmail, $password);
$assignedPage = $peerClient->call($pendingPath);
same(true, str_contains($assignedPage['body'], '代办复核补充协议'), 'The assignee sees that the action will be performed by delegation.');
same(true, str_contains($assignedPage['body'], 'name="data[delegation_version]" value="1"'), 'The workbench submits approval for the displayed delegation.');
$decisionData = $agreement + ['version' => 2, 'decision' => 'signed', 'reason' => '完成新版复核', 'evidence_ref' => 'HTTP-REVIEW-2', 'delegation_version' => 1];
$delegated = $peerClient->call($pendingPath, 'POST', http_build_query([
    'action' => 'agreement.decide', 'csrf' => $peerClient->csrf, 'request_key' => 'review-final-' . $tag, 'data' => $decisionData,
]), ['Content-Type: application/x-www-form-urlencoded']);
same(303, $delegated['code'], 'The delegate can submit the HTML approval form.');
same(true, str_contains($peerClient->call($pendingPath)['body'], '已代办'), 'The decided revision displays the completed delegation.');
$delegatedReceipt = $peerClient->call('/api.php?resource=receipts&company=' . $a . '&key=review-final-' . $tag);
same($reviewLeadId, json_decode($delegatedReceipt['body'], true, flags: JSON_THROW_ON_ERROR)['result']['delegated_by'], 'HTTP receipt preserves the assigning reviewer.');
same($reviewPeerId, $db->row('SELECT decided_by FROM agreement_versions WHERE company_id = ? AND agreement_id = ? AND revision = 2',
    [$a, $agreement['id']])['decided_by'], 'The approved revision records the real signer of the review.');
$comparison = $client->call($contractPath)['body'];
same(true, str_contains($comparison, '签约所用报价第 1 版') && str_contains($comparison, '第 2 版待复核条款') &&
    str_contains($comparison, 'HTTP-REVIEW-2'), 'The current contract compares the original quote and signed supplement.');
same(false, str_contains($peerClient->call($pendingPath)['body'], '查看原报价版本'), 'An approver alone does not see the sales snapshot link.');
$historical = $client->call($contractPath . '&revision=1')['body'];
same(true, str_contains($historical, 'EVIDENCE-' . $tag) && !str_contains($historical, '第 2 版待复核条款'),
    'The original contract terms and signature are visible on the pinned revision.');
if ($browserEvidence = getenv('CRM_TEST_CONTRACT_BROWSER_EVIDENCE')) {
    $launch = proc_open(['node', __DIR__ . '/contract-comparison-browser.cjs', $browserEvidence],
        [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $browserPipes, __DIR__, getenv() + [
            'CRM_BROWSER_EMAIL' => $email, 'CRM_BROWSER_PASSWORD' => $password, 'CRM_BROWSER_CONTRACT_PATH' => $contractPath,
            'CRM_BROWSER_QUOTE_ID' => (string) $quote['id'], 'CRM_BROWSER_SIGNING_REF' => 'EVIDENCE-' . $tag,
        ]);
    same(true, is_resource($launch), 'Chrome contract comparison proof launches.');
    fclose($browserPipes[0]);
    same(0, proc_close($launch), 'Contract and source quote preserve terms, identity and layout.');
}

$mergeTarget = $accounts->create($actor, $a, ['name' => '归并验收保留主体', 'registration_ref' => 'REG-' . $tag]);
$mergeSource = $accounts->create($actor, $a, ['name' => '归并验收历史主体', 'registration_ref' => 'REG-' . $tag]);
$mergeMismatch = $accounts->create($actor, $a, ['name' => '归并验收历史主体', 'registration_ref' => 'DIFFERENT-' . $tag]);
$sourceVersion = $accounts->addAlias($actor, $a, $mergeSource['id'], 1, 'legacy', 'merge-' . $tag)['version'];
$movedContact = $contacts->save($actor, $a, $mergeSource['id'], ['name' => '历史主体联系人', 'job_title' => '采购经理']);
$targetDeal = $opportunities->create($actor, $a, ['account_id' => $mergeTarget['id'], 'title' => '保留主体设备询价',
    'currency' => 'CNY', 'amount' => '1000.00', 'expected_close' => $nextMonth]);
$sourceDeal = $opportunities->create($actor, $a, ['account_id' => $mergeSource['id'], 'title' => '历史主体维护商机',
    'currency' => 'CNY', 'amount' => '1200.00', 'expected_close' => $nextMonth]);
$mergeTargetPath = $path . '&id=' . $mergeTarget['id'];
$mergePath = $mergeTargetPath . '&merge_source=' . $mergeSource['id'];
$mergePage = $client->call($mergePath);
same(200, $mergePage['code'], 'A manager can preview both company-scoped records.');
same(true, str_contains($mergePage['body'], '保留主体设备询价') && str_contains($mergePage['body'], '历史主体维护商机'), 'Both preview sides show their own opportunity activity.');
same('active', $accounts->find($actor, $a, $mergeSource['id'])['state'], 'Preview does not execute the merge.');
same(404, $client->call($mergeTargetPath . '&merge_source=' . $sisterAccount['id'])['code'], 'Preview does not resolve a foreign-company account.');
$mismatchPage = $client->call($mergeTargetPath . '&merge_source=' . $mergeMismatch['id']);
same(true, str_contains($mismatchPage['body'], '识别证据不足') && !str_contains($mismatchPage['body'], '确认归并'), 'Same-name, different registration families cannot be confirmed.');
if ($browserEvidence = getenv('CRM_TEST_MERGE_BROWSER_EVIDENCE')) {
    $launch = proc_open(['node', __DIR__ . '/account-merge-browser.cjs', $browserEvidence],
        [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $browserPipes, __DIR__, getenv() + [
            'CRM_BROWSER_EMAIL' => $email, 'CRM_BROWSER_PASSWORD' => $password, 'CRM_BROWSER_MERGE_PATH' => $mergeTargetPath,
            'CRM_BROWSER_MERGE_SOURCE' => (string) $mergeSource['id'], 'CRM_BROWSER_MERGE_MISMATCH' => (string) $mergeMismatch['id'],
        ]);
    same(true, is_resource($launch), 'Chrome merge proof launches.');
    fclose($browserPipes[0]);
    same(0, proc_close($launch), 'Desktop and phone show the right activity and identity on each side of merge.');
}
$freshSourceVersion = $accounts->addAlias($actor, $a, $mergeSource['id'], $sourceVersion, 'manual', 'revision-' . $tag)['version'];
$mergeFields = ['id' => $mergeTarget['id'], 'version' => 1, 'source_id' => $mergeSource['id'], 'source_version' => $sourceVersion];
$confirmMerge = static fn (array $fields, string $key): array => $client->call($mergePath, 'POST',
    http_build_query(['action' => 'account.merge', 'csrf' => $client->csrf, 'request_key' => $key, 'data' => $fields]),
    ['Content-Type: application/x-www-form-urlencoded']);
same(409, $confirmMerge($mergeFields, 'stale-preview-' . $tag)['code'], 'Updating the source invalidates a previously displayed version.');
same('active', $accounts->find($actor, $a, $mergeSource['id'])['state'], 'A stale confirmation moves no source records.');
$mergeFields['source_version'] = $freshSourceVersion;
$merged = $confirmMerge($mergeFields, 'confirmed-preview-' . $tag);
same(303, $merged['code'], 'The reviewed versions can be confirmed.');
same(true, in_array('Location: ' . $mergeTargetPath, $merged['headers'], true), 'Confirmation returns to the retained account.');
same($movedContact['id'], $contacts->forAccount($actor, $a, $mergeTarget['id'])[0]['id'], 'Existing contact moved to the retained account.');
same($mergeSource['id'], $opportunities->detail($actor, $a, $sourceDeal['id'])['account_id'], 'The historical opportunity retains its original account.');
same($mergeTarget['id'], $opportunities->detail($actor, $a, $targetDeal['id'])['account_id'], 'The retained opportunity remains on its original account.');

$identity->membership($admin, $a, $seller, 'manager', false);
$client->login($email, $password);
same(403, $client->call($mergePath)['code'], 'A seller cannot directly open the company-wide merge preview.');
$sellerCsv = $client->call($csvPath . '&kind=agreement');
same(200, $sellerCsv['code'], 'Sales can download a scoped historical contract report.');
same(true, str_contains($sellerCsv['body'], 'SIGNED-' . $tag), 'CSV contains the legal contract owned by this seller.');
same(false, str_contains($sellerCsv['body'], '绝不出现在旧公司 CSV'), 'Sales CSV does not export sibling objects.');
same(false, str_contains($sellerCsv['body'], '设备维护报价'), 'Record-kind filter restricts the CSV to contracts.');
same(false, str_contains($client->call($reportPath)['body'], '总部报告'), 'Branch-only readers see a generic snapshot title.');
$identity->membership($admin, $a, $seller, 'sales', false);
same(401, $client->call('/api.php?resource=accounts&company=' . $a)['code'], 'Existing browser session expires after role revocation.');
require __DIR__.'/subscription-http.php';
done('HTTP workbench, cookies, request recovery and CSV');
