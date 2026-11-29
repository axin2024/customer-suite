<?php

declare(strict_types=1);

$handoverStep = static function (string $action, string $key, array $data) use ($work, &$handoverVersion, $ops, $delivery, $a, $tag): array {
    $outcome = $ops->execute($delivery, $a, 'handover.' . $action, 'schedule-' . $key . '-' . $tag,
        $work + ['version' => $handoverVersion] + $data)['result'];
    $handoverVersion = $outcome['version'];
    return $outcome;
};
$day14 = gmdate('Y-m-d', time() + 14 * 86400);
$day21 = gmdate('Y-m-d', time() + 21 * 86400);
$workshop = $handoverStep('milestone.add', 'workshop', ['title' => '实施培训', 'due_on' => $day21]);
$dryRun = $handoverStep('milestone.add', 'dry-run', ['title' => '生产演练', 'due_on' => $day14]);
$day7 = gmdate('Y-m-d', time() + 7 * 86400);
$accessReview = $handoverStep('milestone.add', 'access-review', ['title' => '确认实施权限', 'due_on' => $day7]);
$delayData = ['milestone_id' => $dryRun['milestone_id']];
$firstDelay = $handoverStep('milestone.delay', 'first-delay', $delayData + [
    'due_on' => $day21, 'impact' => '演练顺延，人员继续原排班', 'pending_item' => '客户确认演练人员',
]);
$handoverStep('issue.resolve', 'first-resolution', ['issue_id' => $firstDelay['issue_id'], 'resolution' => '客户已确认原排班']);
$day28 = gmdate('Y-m-d', time() + 28 * 86400);
$latestDelay = $handoverStep('milestone.delay', 'latest-delay', $delayData + [
    'due_on' => $day28, 'impact' => '演练再次顺延，需申请新窗口', 'pending_item' => '客户确认新演练窗口',
]);
$handoverStep('issue.add', 'separate-issue', ['title' => '确认文档交付方式']);
$schedule = json_decode($deliveryClient->call('/api.php?company=' . $a . '&resource=handovers&id=' . $work['id'])['body'], true, flags: JSON_THROW_ON_ERROR);
same([$firstDelay['delay_id'], $latestDelay['delay_id'], null], array_column($schedule['issues'], 'delay_id'),
    'Each reschedule has its original independently actionable issue.');
same(404, $deliveryClient->call('/?company=' . $b . '&view=handovers&id=' . $work['id'])['code'],
    'Scheduled milestones and issue associations cannot be read from another company.');
if ($scheduleEvidence = getenv('CRM_TEST_HANDOVER_BROWSER_EVIDENCE')) {
    $scheduleBrowser = proc_open(['python', '-B', __DIR__ . '/handover-schedule-browser.py', $scheduleEvidence],
        [0 => STDIN, 1 => STDOUT, 2 => STDERR], $browserPipes, dirname(__DIR__),
        getenv() + ['CRM_BROWSER_EMAIL' => $deliveryEmail, 'CRM_BROWSER_PASSWORD' => $password, 'CRM_BROWSER_HANDOVER_PATH' => $handoverPath,
            'CRM_BROWSER_HANDOVER_FIRST_DELAY' => (string) $firstDelay['delay_id'], 'CRM_BROWSER_HANDOVER_LATEST_DELAY' => (string) $latestDelay['delay_id'],
            'CRM_BROWSER_HANDOVER_LATEST_ISSUE' => (string) $latestDelay['issue_id'], 'CRM_BROWSER_HANDOVER_DATES' => "$tomorrow,$day7,$day21,$day28"]);
    same(true, is_resource($scheduleBrowser), 'Start the implementer workbench check.');
    same(0, proc_close($scheduleBrowser), 'Implementer can navigate the ordered commitments and exact outstanding issue.');
}
foreach ($schedule['issues'] as $scheduleIssue) {
    if ($scheduleIssue['resolved_at'] === null) {
        $handoverStep('issue.resolve', 'resolve-' . $scheduleIssue['id'], ['issue_id' => $scheduleIssue['id'], 'resolution' => '确认完成']);
    }
}
foreach ([$workshop, $dryRun, $accessReview] as $extraMilestone) {
    $handoverStep('milestone.complete', 'complete-' . $extraMilestone['milestone_id'], ['milestone_id' => $extraMilestone['milestone_id']]);
}
