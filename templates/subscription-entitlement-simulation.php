<?php
declare(strict_types=1);

$simulation = $result['simulation'] ?? null;
$fields = [
    'plan' => ['套餐编号','number',true,''],
    'signed_on' => ['签约日','date',true,''],
    'service_company' => ['服务法人编号','number',true,$chosen],
    'service_account' => ['服务客户编号','number',true,''],
    'subscription' => ['现有订阅编号（选填）','number',false,''],
    'balance_on' => ['实际余额日期（默认签约日）','date',false,''],
];
?>
<section class="panel form-panel" id="entitlement-simulation" aria-labelledby="entitlement-simulation-title">
    <h2 id="entitlement-simulation-title">套餐权益模拟</h2>
    <form method="get" action="/#entitlement-simulation">
        <input type="hidden" name="company" value="<?= e($chosen) ?>">
        <input type="hidden" name="view" value="subscriptions">
        <input type="hidden" name="simulate" value="1">
        <div class="form-grid">
        <?php foreach ($fields as $name => [$label,$type,$required,$default]):
            $value = $query[$name] ?? $default; ?>
            <label><?= e($label) ?>
                <input name="<?= e($name) ?>" type="<?= e($type) ?>" value="<?= e(is_scalar($value) ? $value : $default) ?>"<?= $type === 'number' ? ' min="1" step="1" inputmode="numeric"' : '' ?><?= $required ? ' required' : '' ?>>
            </label>
        <?php endforeach; ?>
        </div>
        <p><button class="primary">比较权益版本</button></p>
    </form>
    <?php if (isset($result['simulation_error'])): ?>
        <p class="notice error" role="alert"><?= e($result['simulation_error']) ?></p>
    <?php endif; ?>
    <?php if ($simulation): ?>
        <h3><?= e($simulation['plan_name']) ?> · <?= e($simulation['plan_code']) ?> · 权益版本 <?= e($simulation['entitlement_rev']) ?></h3>
        <p><?= e($simulation['service_company']) ?> · <?= e($simulation['service_account']) ?> #<?= e($simulation['service_account_id']) ?></p>
        <p>签约日 <?= e($simulation['signed_on']) ?> · 当前版本自 <?= e($simulation['effective_on']) ?> 生效</p>
        <p>模拟首期可用额度按零用量计算。</p>
        <div class="table-scroll" tabindex="0" aria-label="套餐限额对照"><table>
            <thead><tr><th scope="col">计量项</th><th scope="col"><?= $simulation['previous'] ? '版本 ' . e($simulation['previous']['entitlement_rev']) . ' 限额' : '上一版本限额' ?></th>
                <th scope="col">版本 <?= e($simulation['entitlement_rev']) ?> 可用</th><th scope="col">变化</th></tr></thead>
            <tbody><?php foreach ($simulation['metrics'] as $row):
                $change = match (true) {
                    $row['included_units'] === null => '已取消',
                    $simulation['previous'] === null => '初始限额',
                    $row['previous_units'] === null => '新增',
                    $row['change_units'] === 0 => '相同',
                    default => sprintf('%+d', $row['change_units']),
                }; ?>
                <tr><th scope="row"><?= e($row['metric']) ?></th><td><?= e($row['previous_units'] ?? '—') ?></td>
                    <td><?= e($row['balance_units'] ?? '—') ?></td>
                    <td><?= $row['change_units'] !== 0 ? '<strong>' . e($change) . '</strong>' : e($change) ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php if ($simulation['actual']): $actual = $simulation['actual']; ?>
            <h3>实际余额 · 订阅 #<?= e($actual['subscription_id']) ?> · 权益版本 <?= e($actual['entitlement_rev']) ?></h3>
            <p>截至 <?= e($actual['date']) ?> · <?= e(['scheduled'=>'待开通','expired'=>'到期','active'=>'有效','trial'=>'试用','cancelled'=>'已取消'][$actual['state']]) ?>
                · <a href="<?= e(url($base+['id'=>$actual['subscription_id'],'date'=>$actual['date']])) ?>">查看订阅</a></p>
            <div class="table-scroll" tabindex="0" aria-label="实际订阅余额"><table>
                <thead><tr><th scope="col">计量项</th><th scope="col">配额</th><th scope="col">已用</th><th scope="col">剩余</th></tr></thead>
                <tbody><?php foreach ($actual['metrics'] as $metric): ?>
                    <tr><th scope="row"><?= e($metric['metric']) ?></th><td><?= e($metric['included_units']) ?></td>
                        <td><?= e($metric['used_units']) ?></td><td><?= e($metric['balance_units']) ?></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
        <?php endif; ?>
    <?php endif; ?>
</section>
