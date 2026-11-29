<?php

declare(strict_types=1);

$clockLabels = ['response' => '首次响应', 'resolution' => '解决'];
?>
<section class="panel table-panel ticket-overview" aria-labelledby="ticket-overview-title" tabindex="0">
    <h2 id="ticket-overview-title"><?= e($result['title']) ?></h2>
    <section aria-labelledby="ticket-clocks-title">
        <h3 id="ticket-clocks-title">服务时钟</h3>
        <?php if ($result['calendar'] === null): ?>
            <p>此工单尚未启动服务时钟。</p>
        <?php else: ?>
            <div class="ticket-clocks">
                <?php foreach ($result['clocks'] as $kind => $clock): ?>
                    <dl class="ticket-clock" data-state="<?= e($clock['state']) ?>">
                        <dt><?= e($clockLabels[$kind]) ?></dt>
                        <dd class="ticket-clock-state"><?= e($stateNames[$clock['state']]) ?></dd>
                        <dd>剩余 <?= e($clock['remaining_minutes']) ?> 工作分钟</dd>
                        <dd>已用 <?= e($clock['elapsed_minutes']) ?> / <?= e($clock['target_minutes']) ?> 工作分钟</dd>
                        <?php if ($clock['deadline_at'] !== null): ?>
                            <dd>时限 <?= e($clock['deadline_at']) ?> UTC</dd>
                        <?php endif; ?>
                    </dl>
                <?php endforeach; ?>
            </div>
            <?php if ($result['pause_reason'] !== null): ?>
                <p class="ticket-clock-pause"><strong>暂停原因</strong> <?= e($result['pause_reason']) ?></p>
            <?php endif; ?>
            <p><?= e($result['calendar']['timezone']) ?> · 日历第 <?= e($result['calendar']['revision']) ?> 版 · 规则第 <?= e($result['policy_revision']) ?> 版</p>
            <?php if ($result['escalation'] !== null): ?>
                <p>已升级 · <?= e($clockLabels[$result['escalation']['clock_kind']]) ?>超时 · <?= e($result['escalation']['detected_at']) ?> UTC</p>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</section>
