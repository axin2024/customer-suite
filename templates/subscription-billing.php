<?php
declare(strict_types=1);
use CustomerSuite\Money;

$money = static fn(int $minor): string => Money::format($minor,$result['currency']).' '.$result['currency'];
$finance = $actor->has($chosen,'manager','finance');
if ($actor->has($chosen,'manager','sales')) {
    $fields = static function (): void {
        selectField('kind','变更类型',['change'=>'更换套餐','cancel'=>'期末取消']);
        field('effective_on','变更日期（取消时选申请日）','date');field('plan_id','目标套餐编号','number',false);field('entitlement_rev','目标价格版本','number',false);
        field('reason','变更依据');
    };
    $hidden = ['id'=>$result['subscription_id'],'version'=>$result['version']];
    formPanel('试算合同变更',$csrf,'subscription.preview','试算当期费用',$fields,$hidden);
    if (($receipt['action'] ?? null) === 'subscription.preview'):
        $preview = $receipt['result'];
?>
<section id="change-preview" class="panel table-panel" aria-labelledby="change-preview-title">
    <h2 id="change-preview-title">合同变更试算</h2>
    <p><?= e($preview['kind'] === 'cancel' ? '期末取消' : '更换套餐') ?> · 申请 <?= e($preview['requested_on'] ?? $preview['effective_on']) ?> · 生效 <?= e($preview['effective_on']) ?></p>
    <?php if (isset($preview['periods'])): ?>
        <div class="table-scroll" tabindex="0" aria-label="固定费试算与入账账期">
            <table><thead><tr><th scope="col">服务月份</th><th scope="col">变更前固定费</th><th scope="col">变更后固定费</th><th scope="col">差额</th><th scope="col">预计入账</th></tr></thead>
                <tbody><?php foreach ($preview['periods'] as $period): $difference = $period['after_minor'] - $period['before_minor']; ?>
                    <tr><th scope="row"><?= e($period['period']) ?></th><td><?= e($money($period['before_minor'])) ?></td>
                        <td><?= e($money($period['after_minor'])) ?></td><td><?= e($money($difference)) ?></td>
                        <td><?= e($difference === 0 ? '无调整' : ($period['posts_to'] ?? '旧账期无法补建')) ?></td></tr>
                <?php endforeach; ?></tbody>
            </table>
        </div>
        <?php if ($preview['benefits'] !== []): ?>
            <div class="table-scroll" tabindex="0" aria-label="每期权益变更">
                <table><thead><tr><th scope="col">计量项</th><th scope="col">原配额</th><th scope="col">生效后配额</th></tr></thead>
                    <tbody><?php foreach ($preview['benefits'] as $benefit): ?>
                        <tr><th scope="row"><?= e($benefit['metric']) ?></th><td><?= e($benefit['before']) ?></td><td><?= e($benefit['after']) ?></td></tr>
                    <?php endforeach; ?></tbody>
                </table>
            </div>
        <?php endif; ?>
    <?php else: ?>
        <p>变更前 <?= e($money($preview['before_minor'])) ?> · 变更后 <?= e($money($preview['after_minor'])) ?> · 差额 <?= e($money($preview['proration_minor'])) ?></p>
    <?php endif; ?>
</section>
<?php endif;
    formPanel('登记已确认变更',$csrf,'subscription.amend','确认变更',$fields,$hidden);
}
if ($finance) {
    formPanel('生成或重算月度草账',$csrf,'billing.draft','计算账单',static fn()=>field('period','账期','month',true,substr($result['date'],0,7)),['id'=>$result['subscription_id']]);
}
?>
<section id="subscription-statements" class="panel table-panel"><h2>月度账单</h2><p>下月预计固定费 <?= e($money($result['next_fixed_minor'])) ?></p>
<?php if ($result['statements'] === []): ?><p class="empty">暂无可查看的月度账单。</p><?php else: ?>
<div class="table-scroll" tabindex="0" aria-label="月度账单列表"><table class="subscription-bill-list"><thead><tr><th scope="col">账期</th><th scope="col">状态</th><th scope="col">版本</th><th scope="col">金额</th></tr></thead><tbody>
<?php foreach ($result['statements'] as $item): ?><tr><td><a href="<?= e(url($base+['date'=>$result['date'],'statement'=>$item['id']])) ?>#subscription-bill"><?= e($item['billing_period']) ?></a></td>
<td><?= $item['state']==='locked'?'已锁定':'待复核' ?></td><td><?= e($item['revision']) ?></td><td><?= e($money($item['total_minor'])) ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?></section>
<?php if (!isset($result['statement'])) { return; }
$bill = $result['statement'];
$ref = ['id'=>$bill['statement_id'],'version'=>$bill['statement_rev']];
$kinds = ['fixed'=>'固定费','overage'=>'超量费','adjustment'=>'跨期调整','field_service'=>'现场服务'];
$groups = array_fill_keys(array_keys($kinds), []);
foreach ($bill['lines'] as $line) {
    $groups[$line['kind']][] = $line;
}
$disputesByUsage = array_column($bill['disputes'], 'id', 'usage_id');
$overageUsages = array_column($groups['overage'], 'usage_id');
$disputeStates = ['open'=>'待复核','held'=>'继续冻结','credited'=>'已抵扣','denied'=>'驳回'];
?>
<section id="subscription-bill" class="panel table-panel" tabindex="-1" aria-labelledby="subscription-bill-title">
<h2 id="subscription-bill-title"><?= e($bill['billing_period']) ?> 账单 #<?= e($bill['statement_id']) ?></h2>
<?php if (isset($result['renewal_back'])): ?><a class="pager" href="<?= e(url($result['renewal_back'])) ?>">← 返回续约 #<?= e($result['renewal_back']['id']) ?></a><?php endif; ?>
<p>版本 v<?= e($bill['statement_rev']) ?> · <?= $bill['state'] === 'locked' ? '已锁定' : '待复核' ?></p>
<p>合计 <?= e($money($bill['total_minor'])) ?> · 争议冻结 <?= e($money($bill['disputed_minor'])) ?> · 已收 <?= e($money($bill['paid_minor'])) ?> · 可收 <?= e($money($bill['collectible_minor'])) ?></p>
<ul aria-label="账单构成">
<?php foreach ($kinds as $kind => $label): $amount = array_sum(array_column($groups[$kind], 'amount_minor')); ?>
    <li><?php if ($groups[$kind] === []): ?><?= e($label) ?> <?= e($money($amount)) ?>
    <?php else: ?><a href="#billing-lines-<?= e($kind) ?>"><?= e($label) ?> <?= e($money($amount)) ?></a><?php endif; ?></li>
<?php endforeach; ?>
</ul>
<?php foreach ($groups as $kind => $lines): if ($lines === []) { continue; } ?>
    <h3 id="billing-lines-<?= e($kind) ?>" tabindex="-1"><?= e($kinds[$kind]) ?>明细</h3>
    <div class="table-scroll" tabindex="0" aria-labelledby="billing-lines-<?= e($kind) ?>"><table>
        <thead><tr><th scope="col">账单行</th><th scope="col">来源账期</th><th scope="col">项目</th><th scope="col">原用量号</th>
            <th scope="col">计费数量</th><th scope="col">金额</th><th scope="col">价格版本</th>
            <?php if ($kind === 'overage'): ?><th scope="col">争议</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($lines as $line): $disputeId = $kind === 'overage' ? ($disputesByUsage[$line['usage_id']] ?? null) : null; ?>
            <tr><td><?= e($line['id']) ?></td><td><?= e($line['origin_period']) ?></td><td><?= e($kinds[$kind]) ?></td>
                <td><?= e($line['usage_id']) ?></td><td><?= e($line['quantity']) ?></td><td><?= e($money($line['amount_minor'])) ?></td>
                <td>#<?= e($line['plan_id']) ?> / <?= e($line['rate_rev']) ?></td>
                <?php if ($kind === 'overage'): ?><td><?php if ($disputeId !== null): ?><a id="billing-dispute-link-<?= e($disputeId) ?>"
                    href="#billing-dispute-<?= e($disputeId) ?>">争议 #<?= e($disputeId) ?></a><?php else: ?>—<?php endif; ?></td><?php endif; ?></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
<?php endforeach; ?>
<?php foreach ($bill['credits'] as $credit): ?><p>调整 #<?= e($credit['id']) ?> · 用量 #<?= e($credit['usage_id']) ?> · 减少 <?= e($credit['units']) ?> · <?= e($credit['reason']) ?></p><?php endforeach; ?>
<?php foreach ($bill['disputes'] as $case): ?>
<section aria-labelledby="billing-dispute-<?= e($case['id']) ?>">
<h3 id="billing-dispute-<?= e($case['id']) ?>" tabindex="-1">争议 #<?= e($case['id']) ?></h3>
<p><?= e($disputeStates[$case['state']]) ?> · 用量 #<?= e($case['usage_id']) ?> · <?= e($case['units']) ?> 单位</p>
<p><?= in_array($case['state'], ['open','held'], true) ? '冻结金额' : '原争议金额' ?> <?= e($money($case['disputed_minor'])) ?></p>
<p>申诉原因 <?= e($case['reason']) ?></p>
<?php if ($case['decision_reason'] !== null): ?><p>复核依据 <?= e($case['decision_reason']) ?></p><?php endif; ?>
<?php if ($finance): ?><p>处理人 <?= $case['decided_by'] === null ? '待财务复核' : e($case['reviewer_name'] . ' #' . $case['decided_by']) ?></p><?php endif; ?>
<?php if ($finance && in_array($case['state'],['open','held'],true)) {
    formPanel('处理争议 #'.$case['id'],$csrf,'dispute.decide','保存决定',static function (): void {
        selectField('decision','处理结果',['held'=>'冻结争议金额','credited'=>'批准冲减用量','denied'=>'驳回争议']);field('reason','复核依据');
    },$ref+['dispute_id'=>$case['id'],'dispute_rev'=>$case['revision']]);
} ?>
<?php if (in_array($case['usage_id'], $overageUsages, true)): ?>
        <a class="pager" href="#billing-dispute-link-<?= e($case['id']) ?>">返回账单行</a>
<?php endif; ?>
</section>
<?php endforeach; ?>
<?php foreach ($bill['payments'] as $payment): ?><p>到账 <?= e($payment['received_on']) ?> · <?= e($payment['receipt_no']) ?> · <?= e($money($payment['amount_minor'])) ?></p><?php endforeach; ?></section>
<?php if ($bill['due_on'] !== null): ?><p>账单到期日 <time><?= e($bill['due_on']) ?></time></p><?php endif; ?>
<?php
if ($actor->has($chosen,'manager','service')) {
    $choices = [];
    foreach ($bill['lines'] as $line) {
        if ($line['kind']==='overage') { $choices[$line['id']] = '用量 #'.$line['usage_id'].' · '.$money($line['amount_minor']); }
    }
    if ($choices) {
        formPanel('用量争议',$csrf,'dispute.raise','提交财务复核',static function () use ($choices): void {
            selectField('line_id','账单行',$choices); field('units','争议数量','number');field('reason','原因');
        },$ref);
    }
}
if ($finance && $bill['state']==='draft') {
    formPanel('复核草账',$csrf,'billing.lock','锁定当前版本',static function () use ($bill): void {
        echo '<p>',e($bill['billing_period']),' · v',e($bill['statement_rev']),'</p>';
        field('due_on', '账单到期日（默认锁定后 30 天）', 'date', false);
    },$ref+['digest'=>$bill['digest']]);
}
if ($finance && $bill['state']==='locked') {
    echo '<a href="',e('/export.php?'.http_build_query(['company'=>$chosen,'statement'=>$bill['statement_id']])),'">导出开票明细 CSV</a>';
    formPanel('登记付款回执',$csrf,'billing.payment','确认到账',static function (): void {
        field('receipt_no','付款机构回执号');field('received_on','到账日期','date');field('amount','到账金额');
    },$ref);
}
