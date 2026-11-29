<?php

declare(strict_types=1);

use CustomerSuite\Access;

$marketingEmail = $tag . '.marketing@example.test';
$marketer = $identity->addUser($admin, '线索工作台营销人员', $marketingEmail, $password);
$identity->membership($admin, $a, $marketer, 'marketing', true);
$nextSeller = $identity->addUser($admin, '线索接收销售', $tag . '.next-sales@example.test', $password);
$identity->membership($admin, $a, $nextSeller, 'sales', true);
$marketing = new Access($db, $marketer);
$marketingClient = new WorkbenchClient($base);
$marketingClient->login($marketingEmail, $password);
$campaign = $ops->execute($marketing, $a, 'campaign.create', 'lead-filters-campaign-' . $tag,
    ['code' => 'LEAD-FILTER', 'name' => '合成线索来源', 'channel' => 'web'])['result']['id'];
$intake = static function (string $suffix, string $name, string $source, int $offset = 0, ?string $contactKey = null) use (
    $tag, $ops, $marketing, $a, $campaign,
): array {
    return $ops->execute($marketing, $a, 'lead.receive', 'lead-filter-' . $suffix . '-' . $tag, [
        'campaign_id' => $campaign, 'name' => $name, 'email' => $tag . '.' . ($contactKey ?? $suffix) . '@example.test',
        'source' => $source, 'external_id' => strtoupper($suffix), 'occurred_at' => gmdate('Y-m-d\TH:i:s\Z', time() + $offset),
    ])['result'];
};
$target = $intake('desktop', '桌面线索样例', 'WEB-FORM', -60);
$sameTarget = $intake('later', '桌面线索样例', 'field-expo', 0, 'desktop');
$phoneTarget = $intake('phone', '手机线索样例', 'web-form');
$otherOwner = $intake('other-owner', '另一销售的线索', 'web-form');
$otherSource = $intake('other-source', '其他来源线索', 'partner-list');
same($target['id'], $sameTarget['id'], 'Multiple source touches identify the same lead.');
foreach ([[$sameTarget, $seller], [$phoneTarget, $seller], [$otherOwner, $nextSeller], [$otherSource, $seller]] as [$lead, $owner]) {
    $ops->execute($marketing, $a, 'lead.reassign', 'lead-filters-owner-' . $lead['id'] . '-' . $tag,
        ['id' => $lead['id'], 'version' => $lead['version'], 'owner_id' => $owner, 'reason' => '登记初始分配']);
}
$leadApi = '/api.php?company=' . $a . '&resource=leads&state=all&source=WEB-FORM&owner=';
$matches = json_decode($marketingClient->call($leadApi . $seller)['body'], true, flags: JSON_THROW_ON_ERROR)['items'];
same([$phoneTarget['id'], $target['id']], array_column($matches, 'id'), 'Source and owner filters intersect without duplicating multiple touches.');
same('field-expo', $matches[1]['recent_source'], 'The queue distinguishes the most recent touch from an earlier matching source.');
$hidden = json_decode($client->call($leadApi . $nextSeller)['body'], true, flags: JSON_THROW_ON_ERROR);
same([], $hidden['items'], 'A seller cannot use an owner filter to browse another seller’s assigned leads.');
same(404, $marketingClient->call('/api.php?company=' . $b . '&resource=leads&state=all&source=web-form')['code'], 'Filters cannot cross companies.');
if ($evidence = getenv('CRM_TEST_LEAD_BROWSER_EVIDENCE')) {
    $browser = proc_open(['python', '-B', __DIR__ . '/lead-filters-browser.py', $evidence],
        [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, dirname(__DIR__),
        getenv() + ['CRM_BROWSER_EMAIL' => $marketingEmail, 'CRM_BROWSER_PASSWORD' => $password,
            'CRM_BROWSER_LEADS_PATH' => '/?company=' . $a . '&view=leads', 'CRM_BROWSER_LEAD_OWNER' => (string) $seller,
            'CRM_BROWSER_LEAD_NEW_OWNER' => (string) $nextSeller]);
    same(true, is_resource($browser), 'Start the marketing queue browser check.');
    same(0, proc_close($browser), 'Marketing can filter, assign and see durable outcomes at both widths.');
}
