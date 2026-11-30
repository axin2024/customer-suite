<?php

declare(strict_types=1);

use CustomerSuite\RenewalFollowupRules;

$selected = null;
foreach ($result['followup_rules'] as $rule) {
    if ($rule['code'] === $result['followup_selected']) {
        $selected = RenewalFollowupRules::decode($rule);
        break;
    }
}
$settings = $selected['settings'] ?? [
    'plan_ids' => [], 'priority' => 100, 'expiry_days' => 30, 'overdue_days' => 7,
    'drop_percent' => 30, 'window_days' => 28, 'metric' => 'api_calls', 'conditions' => 'any',
    'timezone' => 'Asia/Shanghai', 'quiet_start' => '21:00', 'quiet_end' => '09:00',
    'steps' => [['channel' => 'email', 'delay_hours' => 0, 'subject' => '订阅续约沟通', 'body' => '您好，请回复此邮件确认续约沟通时间。']],
];
?>
    <details class="panel table-panel" <?= $result['followup_rules'] === [] && $result['followup_selected'] === null ? '' : 'open' ?>>
    <summary>自动续约跟进规则</summary>
    <ul>
    <?php foreach ($result['followup_rules'] as $rule): ?>
        <li><a href="<?= e(url($board + ['rule' => $rule['code']])) ?>"><?= e($rule['code']) ?></a>
            · 草稿 v<?= e($rule['draft_revision']) ?>
            · <?= $rule['published_revision'] === null ? '未发布' : '已发布 v' . e($rule['published_revision']) ?></li>
    <?php endforeach; ?>
    </ul>
    <?php if ($selected !== null): ?>
        <p><a href="<?= e(url($board)) ?>">配置新规则</a></p>
        <p><a href="<?= e(url($board + ['rule' => $selected['code'], 'rule_revision' => $selected['draft_revision']])) ?>">干跑预览 v<?= e($selected['draft_revision']) ?></a></p>
        <?php if ($selected['draft_revision'] !== $selected['published_revision']) {
            operation($csrf, 'followup.rule-decide', '批准并发布 v' . $selected['draft_revision'], static function (): void {},
                ['code' => $selected['code'], 'version' => $selected['draft_revision'], 'decision' => 'publish']);
        }
        if ($selected['published_revision'] !== null) {
            operation($csrf, 'followup.rule-decide', '撤回 v' . $selected['published_revision'], static function (): void {},
                ['code' => $selected['code'], 'version' => $selected['published_revision'], 'decision' => 'withdraw']);
        } ?>
    <?php endif; ?>
    <?php if (isset($result['followup_preview'])): $preview = $result['followup_preview']; ?>
        <h3><?= e($preview['code']) ?> v<?= e($preview['revision']) ?> · 干跑预览</h3>
        <p>核对时刻 <time><?= e($preview['as_of']) ?></time></p>
        <div class="table-scroll" tabindex="0" aria-label="命中和排除的订阅">
            <table>
                <thead><tr><th scope="col">订阅</th><th scope="col">判定</th><th scope="col">结算用量</th><th scope="col">账单逾期</th></tr></thead>
                <tbody><?php foreach ($preview['items'] as $item): ?>
                    <tr><th scope="row">#<?= e($item['subscription_id']) ?> · 到期 <?= e($item['term_end']) ?></th>
                        <td><?= $item['matched'] ? '命中' : e(renewalFollowupReason($item['reason'])) ?></td>
                        <td><?php renewalFollowupSignals($item, 'usage'); ?></td>
                        <td><?php renewalFollowupSignals($item, 'billing'); ?></td></tr>
                <?php endforeach; ?></tbody>
            </table>
        </div>
        <?php if ($preview['items'] === []): ?><p>本页没有待核对订阅。</p><?php endif; ?>
        <?php if ($preview['next_after'] !== null): ?>
            <a class="pager" href="<?= e(url($board + ['rule' => $preview['code'], 'rule_revision' => $preview['revision'], 'rule_after' => $preview['next_after']])) ?>">下一页预览</a>
        <?php endif; ?>
    <?php endif; ?>
    <?php formPanel($selected === null ? '新建规则' : '修订 ' . $selected['code'], $csrf, 'followup.rule-save', '保存草稿',
        static function () use ($settings, $selected): void {
            if ($selected === null) {
                field('code', '规则编码');
            }
            foreach (['priority' => '优先级（数字越小越先执行）', 'expiry_days' => '到期窗口天数',
                'drop_percent' => '用量降幅（%）', 'window_days' => '每个结算窗口天数'] as $key => $label) {
                field('settings][' . $key, $label, 'number', true, $settings[$key]);
            }
            ?><label>账单逾期天数<input type="number" min="0" max="365" required name="data[settings][overdue_days]" value="<?= e($settings['overdue_days']) ?>"></label><?php
            field('settings][plan_ids_csv', '套餐编号（逗号分隔）', 'text', true, implode(',', $settings['plan_ids']));
            field('settings][metric', '用量指标', 'text', true, $settings['metric']);
            ?>
            <label>触发条件<select name="data[settings][conditions]">
                <option value="any" <?= $settings['conditions'] === 'any' ? 'selected' : '' ?>>账单或用量任一命中</option>
                <option value="all" <?= $settings['conditions'] === 'all' ? 'selected' : '' ?>>账单和用量均命中</option>
            </select></label>
            <?php
            field('settings][timezone', '收件时区（IANA）', 'text', true, $settings['timezone']);
            field('settings][quiet_start', '静默开始', 'time', true, $settings['quiet_start']);
            field('settings][quiet_end', '静默结束', 'time', true, $settings['quiet_end']);
            ?>
            <label>模板和跟进顺序
                <span>每行使用「email 或 task | 启动后小时数 | 标题 | 正文」，按顺序填写最多 12 步。</span>
                <textarea name="data[settings][step_lines]" rows="5" required><?= e(implode("\n", array_map(
                    static fn (array $s): string => implode(' | ', [$s['channel'], $s['delay_hours'], $s['subject'], $s['body']]), $settings['steps']))) ?></textarea>
            </label>
            <?php
        }, ['version' => $selected['draft_revision'] ?? 0] + ($selected === null ? [] : ['code' => $selected['code']])); ?>
    <?php $scan = ($receipt['action'] ?? null) === 'followup.scan' ? ($receipt['result'] ?? null) : null;
    if ($scan !== null): ?><p>本批新建 <?= e(count($scan['items'])) ?> 条跟进序列。</p><?php endif;
    $after = $scan['next_after'] ?? null;
    operation($csrf, 'followup.scan', $after === null ? '扫描已发布规则' : '扫描下一批订阅', static function (): void {},
        $after === null ? [] : ['after' => $after]); ?>
    </details>
