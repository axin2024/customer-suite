<?php

declare(strict_types=1);

use CustomerSuite\HealthSnapshots;
use CustomerSuite\Money;
use CustomerSuite\Outreach;

$board = ['company' => $chosen, 'view' => 'retention', 'month' => $result['month']];
$returnTo = $board + ($result['before'] === null ? [] : ['before' => $result['before']]);
$states = ['open' => '待跟进', 'working' => '跟进中', 'renewed' => '已续签', 'lost' => '流失'];
$money = static fn (int $minor, string $currency): string => Money::format($minor, $currency) . ' ' . $currency;

if (!isset($result['case'])):
?>
    <section class="panel table-panel retention-filters">
        <form class="retention-filter" method="get">
            <input type="hidden" name="view" value="retention">
            <input type="hidden" name="company" value="<?= e($chosen) ?>">
            <label>最后服务月 <input type="month" name="month" value="<?= e($result['month']) ?>" required></label>
            <button>查看当月</button>
        </form>
        <?php if ($actor->has($chosen, 'manager')) {
            operation($csrf, 'retention.scan', '扫描本月到期订阅', static function (): void {}, ['month' => $result['month']]);
        } ?>
    </section>
    <?php if ($result['summary'] !== []): ?>
        <section class="panel table-panel">
            <h2>本月续期金额与闭环结果</h2>
            <div class="table-scroll" tabindex="0" aria-label="按币种汇总">
                <table class="retention-summary">
                    <thead><tr><th scope="col">币种</th><th scope="col">待续金额</th><th scope="col">已签续期</th>
                        <th scope="col">成功</th><th scope="col">流失</th><th scope="col">已结案成功率</th></tr></thead>
                    <tbody><?php foreach ($result['summary'] as $s): ?>
                        <tr><th scope="row"><?= e($s['currency']) ?></th>
                            <td><?= e($money((int) $s['forecast_minor'], $s['currency'])) ?></td>
                            <td><?= e($money((int) $s['signed_minor'], $s['currency'])) ?></td>
                            <td><?= e($s['renewed']) ?></td><td><?= e($s['lost']) ?></td>
                            <td><?= $s['win_rate_bps'] === null ? '暂无结案' : e($s['win_rate_bps'] / 100) . '%' ?></td></tr>
                    <?php endforeach; ?></tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
    <?php if ($result['items'] === []): ?>
        <p class="empty">所选月份和页码没有可查看的续约案件。</p>
        <?php if ($result['before'] !== null): ?><a href="<?= e(url($board)) ?>">返回当月首页</a><?php endif; ?>
    <?php endif; ?>
    <?php
    $windowLabels = ['expired' => '已到期', 'soon' => '未来 30 天内到期', 'later' => '30 天后到期'];
    if ($result['windows'] !== []): ?>
        <p class="renewal-window-date">以 <time datetime="<?= e($result['window_as_of']) ?>"><?= e($result['window_as_of']) ?></time> UTC 归类</p>
    <?php endif; ?>
    <?php foreach ($result['windows'] as $window => $cases): ?>
        <section class="renewal-window" aria-labelledby="window-<?= e($window) ?>">
            <h2 id="window-<?= e($window) ?>"><?= e($windowLabels[$window]) ?></h2>
            <?php foreach ($cases as $case): ?>
                <article class="panel table-panel renewal-case" id="retention-<?= e($case['id']) ?>">
                    <div>
                        <h3><a href="<?= e(url($returnTo + ['id' => $case['id']])) ?>"><?= e($case['payer_name']) ?> · 续约 #<?= e($case['id']) ?></a></h3>
                        <p><?= e($case['owner_name']) ?> · 到期日（不含） <time><?= e($case['term_end']) ?></time></p>
                        <p><?= e($states[$case['state']]) ?><?php if ($case['follow_up'] !== null): ?> · 下次跟进 <time><?= e($case['follow_up']) ?></time><?php endif; ?></p>
                    </div>
                    <p class="renewal-amount">预计 <?= e($money($case['forecast_minor'], $case['currency'])) ?></p>
                </article>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
    <?php if ($result['next_before'] !== null): ?><a class="pager" href="<?= e(url($board + ['before' => $result['next_before']])) ?>">下一页</a><?php endif; ?>
<?php else:
    $case = $result['case'];
    $agreement = ['company' => $chosen, 'view' => 'success-contracts', 'id' => $case['agreement_id']];
    $subscriptionParams = ['company' => $chosen, 'view' => 'subscriptions', 'month' => $result['month'], 'renewal_case' => $case['id']];
    if ($result['before'] !== null) { $subscriptionParams['renewal_before'] = $result['before']; }
    if (isset($query['related_before'])) { $subscriptionParams['related_before'] = $query['related_before']; }
?>
    <a class="pager" href="<?= e(url($returnTo)) ?>#retention-<?= e($case['id']) ?>">← 返回 <?= e($result['month']) ?> 续约看板</a>
    <section class="panel table-panel renewal-heading">
        <h2><?= e($case['payer_name']) ?></h2>
        <p>续约 #<?= e($case['id']) ?> · <a href="<?= e(url($agreement)) ?>">合同 <?= e($case['reference_no']) ?></a> v<?= e($case['agreement_revision']) ?> · 负责人 <?= e($case['owner_name']) ?></p>
        <p><?= e($states[$case['state']]) ?> · 到期日（不含） <time><?= e($case['term_end']) ?></time> · 预计续期 <?= e($money($case['forecast_minor'], $case['currency'])) ?></p>
    </section>
    <div class="renewal-evidence">
        <section class="panel table-panel">
            <h2>风险依据</h2>
            <?php if ($case['health'] !== null): $health = $case['health']; ?>
                <p><a href="<?= e(url($agreement + ['snapshot' => $health['id']])) ?>#health-snapshot"><?= e(HealthSnapshots::BANDS[$health['band']]) ?> · <?= e($health['score']) ?> 分 · 查看评分依据</a></p>
                <p><time><?= e($health['updated_at']) ?></time> UTC · 合同 v<?= e($health['agreement_revision']) ?> · 评分模型 v<?= e($health['model_version']) ?></p>
            <?php else: ?><p>尚未采集此合同的健康度快照。</p><?php endif; ?>
        </section>
        <section class="panel table-panel">
            <h2>最近一次渠道触达</h2>
            <?php if ($case['outreach'] !== null): $outreach = $case['outreach']; ?>
                <p><?= $outreach['state'] === 'delivered' ? '渠道已确认' : '仅有演练回执' ?> · <?= e(Outreach::CHANNELS[$outreach['channel']]) ?></p>
                <p><time><?= e($outreach['updated_at']) ?></time> UTC · <?= e($outreach['provider_reference']) ?></p>
                <a href="<?= e(url(array_filter(['company' => $chosen, 'view' => 'renewals', 'id' => $outreach['renewal_id'],
                    'outreach_after' => $outreach['id'] - 1]))) ?>#outreach-<?= e($outreach['id']) ?>">查看触达回执</a>
            <?php else: ?><p>暂无渠道确认的触达回执。</p><?php endif; ?>
        </section>
        <section class="panel table-panel">
            <h2><?= $case['close_reason'] === null ? '跟进事项' : '结案说明' ?></h2>
            <p><?= e($case['close_reason'] ?? $case['retention_action'] ?? '尚未安排跟进。') ?></p>
            <?php if ($case['follow_up'] !== null): ?><p>下次跟进 <time><?= e($case['follow_up']) ?></time></p><?php endif; ?>
        </section>
    </div>
    <section class="panel table-panel">
        <h2>关联订阅与账单</h2>
        <?php if ($case['subscriptions']['items'] === []): ?><p>这页没有可查看的关联订阅。</p><?php endif; ?>
        <ul class="renewal-subscriptions">
            <?php foreach ($case['subscriptions']['items'] as $sub): $link = url($subscriptionParams + ['id' => $sub['subscription_id']]); ?>
                <li><a href="<?= e($link) ?>">订阅 #<?= e($sub['subscription_id']) ?></a>
                    <span><?= e($sub['beneficiary']) ?> · <?= e($sub['seats']) ?> 席位</span>
                    <a href="<?= e($link) ?>#subscription-statements" aria-label="查看订阅 <?= e($sub['subscription_id']) ?> 的月度账单">月度账单</a>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($case['subscriptions']['next_before'] !== null): ?>
            <a class="pager" href="<?= e(url($returnTo + ['id' => $case['id'], 'related_before' => $case['subscriptions']['next_before']])) ?>">更多订阅</a>
        <?php endif; ?>
    </section>
    <?php if (in_array($case['state'], ['open', 'working'], true)) {
        $hidden = ['id' => $case['id'], 'version' => $case['version']];
        formPanel('安排保留动作', $csrf, 'retention.follow', '保存跟进', static function () use ($case): void {
            field('follow_up', '跟进日期', 'date', true, $case['follow_up']);
            field('forecast', '预计续期金额（' . $case['currency'] . '）', 'text', true, Money::format($case['forecast_minor'], $case['currency']));
            field('reason', '保留动作', 'text', true, $case['retention_action']);
        }, $hidden);
        formPanel('关闭续约案件', $csrf, 'retention.close', '确认结果', static function (): void {
            selectField('outcome', '结果', ['renewed' => '已签续期', 'lost' => '流失']);
            field('signed_agreement_id', '续期合同号（成功时必填）', 'number', false);
            field('reason', '结果说明');
        }, $hidden);
    } ?>
<?php endif; ?>
