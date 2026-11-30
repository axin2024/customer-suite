<?php

declare(strict_types=1);

$seqStates = ['running' => '执行中', 'paused' => '已暂停', 'takeover' => '待人工接管', 'finished' => '已完成', 'closed' => '已关闭', 'suppressed' => '已抑制'];
$stepStates = ['pending' => '待发送或建待办', 'unconfirmed' => '待渠道查单', 'delivered' => '渠道已接受', 'task' => '已建待办', 'cancelled' => '已取消'];
?>
<section class="panel table-panel" id="renewal-followups">
    <h2>自动跟进与回复</h2>
    <?php if ($case['signed_contract'] !== null): $signed = $case['signed_contract']; ?>
        <p>已签续约额 <strong><?= e($money($case['signed_minor'], $case['currency'])) ?></strong>
            · 合同 <?= e($signed['reference_no']) ?> #<?= e($case['signed_agreement_id']) ?> v<?= e($case['signed_revision']) ?>
            · 生效 <time><?= e($signed['starts_on']) ?></time> · 签署 <time><?= e($signed['signed_at']) ?></time> UTC
            <?php if ($actor->has($chosen, 'manager')): ?>
                <a href="<?= e(url(['company' => $chosen, 'view' => 'agreements', 'id' => $case['signed_agreement_id'], 'revision' => $case['signed_revision']])) ?>">查看已签合同</a>
            <?php endif; ?></p>
    <?php elseif ($case['state'] === 'lost'): ?><p>已记录流失 · <?= e($case['close_reason']) ?></p><?php endif; ?>
    <?php if ($case['closed_at'] !== null): ?><p>案件结案 <time><?= e($case['closed_at']) ?></time> UTC</p><?php endif; ?>
    <?php if ($case['followups']['items'] === []): ?><p>本页暂无自动跟进序列。</p><?php endif; ?>
    <?php foreach ($case['followups']['items'] as $seq): ?>
        <article class="renewal-followup-sequence" id="followup-<?= e($seq['id']) ?>">
            <h3>订阅 #<?= e($seq['subscription_id']) ?> · <?= e($seqStates[$seq['state']]) ?></h3>
            <p><?= e($seq['rule_code']) ?> v<?= e($seq['rule_revision']) ?> · 启动 <time><?= e($seq['started_at']) ?></time> UTC
                · 启动时案件预测 <?= e($money($seq['forecast_minor'], $seq['currency'])) ?></p>
            <p>用量 <?php renewalFollowupSignals($seq['evidence'], 'usage'); ?> · 账单 <?php renewalFollowupSignals($seq['evidence'], 'billing'); ?></p>
            <?php if ($seq['reason'] !== null): ?><p><?= e(renewalFollowupReason($seq['reason'])) ?> · <time><?= e($seq['changed_at']) ?></time> UTC</p><?php endif; ?>
            <div class="table-scroll" tabindex="0" aria-label="触达时间线">
                <table>
                    <thead><tr><th scope="col">渠道</th><th scope="col">状态</th><th scope="col">排程 UTC</th><th scope="col">状态更新时间 UTC</th><th scope="col">回执与回复</th></tr></thead>
                    <tbody><?php foreach ($seq['steps'] as $step): ?>
                        <tr><th scope="row"><?= $step['channel'] === 'email' ? '邮件' : '客户经理待办' ?></th>
                            <td><?= e($stepStates[$step['state']]) ?><?= $step['reason'] === null ? '' : ' · ' . e(renewalFollowupReason($step['reason'])) ?></td>
                            <td><time><?= e($step['scheduled_at']) ?></time></td><td><?= e($step['confirmed_at'] ?? '—') ?></td>
                            <td><?= e($step['provider_ref'] ?? '—') ?>
                                <?php if ($step['first_reply_at'] !== null): ?> · 回复 <?= e($step['reply_count']) ?> 条 · <time><?= e($step['first_reply_at']) ?></time> UTC<?php endif; ?></td></tr>
                    <?php endforeach; ?></tbody>
                </table>
            </div>
            <?php foreach ($seq['tasks'] as $task): ?>
                <p><strong><?= e($task['title']) ?></strong> · <?= e($case['owner_name']) ?> · <time><?= e($task['opened_at']) ?></time> UTC
                    · <?= $task['closed_at'] === null ? '待处理' : '已关闭' ?></p>
                <p><?= e($task['body']) ?></p>
            <?php endforeach; ?>
            <?php $actions = match ($seq['state']) {
                'running' => ['pause' => '暂停', 'takeover' => '人工接管', 'close' => '关闭跟进'],
                'paused' => ['resume' => '恢复', 'takeover' => '人工接管', 'close' => '关闭跟进'],
                'finished', 'suppressed' => ['takeover' => '人工接管', 'close' => '关闭跟进'],
                'takeover' => ['close' => '关闭跟进'], default => [],
            };
            if ($actions !== []): ?>
                <details><summary>处理跟进</summary>
                    <?php operation($csrf, 'followup.change', '保存跟进操作', static function () use ($actions): void {
                        selectField('transition', '操作', $actions);
                        field('reason', '原因');
                    }, ['id' => $seq['id']]); ?>
                </details>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    <?php if ($case['followups']['next_after'] !== null): ?>
        <a class="pager" href="<?= e(url($returnTo + ['id' => $case['id'], 'followup_after' => $case['followups']['next_after']])) ?>#renewal-followups">更多跟进</a>
    <?php endif; ?>
</section>
