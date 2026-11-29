<?php
declare(strict_types=1);
$opening = $openingPreview['opening'];
$rate = $openingPreview['rate'];
?>
<section id="subscription-opening" class="panel" aria-labelledby="subscription-opening-title">
    <h2 id="subscription-opening-title">确认订阅开通</h2>
    <dl>
        <dt>签约付款主体</dt><dd><?= e($openingPreview['payer']['company']) ?> · <?= e($openingPreview['payer']['name']) ?> #<?= e($openingPreview['payer']['id']) ?></dd>
        <dt>服务对象</dt><dd><?= e($openingPreview['beneficiary']['company']) ?> · <?= e($openingPreview['beneficiary']['name']) ?> #<?= e($openingPreview['beneficiary']['id']) ?></dd>
        <dt>签约行项目</dt><dd>合同 #<?= e($opening['agreement_id']) ?> · 签署版本 <?= e($opening['agreement_revision']) ?> · 第 <?= e($opening['line_no']) ?> 行 · <?= e($openingPreview['product_code']) ?></dd>
        <dt>服务周期</dt><dd><?= e($opening['term_start']) ?> 至 <?= e($opening['term_end']) ?>（截止日不含） · <?= e($opening['billing_timezone']) ?></dd>
        <dt>分配席位</dt><dd><?= e($opening['seats']) ?> / 已签 <?= e($openingPreview['contract_quantity']) ?> · <?= $opening['mode'] === 'paid' ? '付费' : '试用' ?></dd>
        <dt>签约日</dt><dd><?= e($openingPreview['signed_on']) ?></dd>
        <dt>套餐版本有效期</dt><dd><?= e($rate['name']) ?> · 权益版本 <?= e($rate['entitlement_rev']) ?> · <?= e($rate['effective_on']) ?>
            <?= $rate['ends_before'] === null ? '起' : '至 ' . e($rate['ends_before']) . '（截止日不含）' ?></dd>
    </dl>
    <h3><?= e($openingPreview['first_period']) ?> 首期权益</h3>
    <?php if ($rate['metrics']): ?>
        <ul>
            <?php foreach ($rate['metrics'] as $metric): ?>
                <li><?= e($metric['metric']) ?> · <?= e($metric['included_units']) ?> 单位 · 超量单价 <?= e($rate['currency']) ?> <?= e(CustomerSuite\Money::format($metric['overage_minor'], $rate['currency'])) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php else: ?>
        <p>此版本无用量额度。</p>
    <?php endif; ?>
    <?php operation($csrf, 'subscription.open', '确认开通订阅', static function (): void {}, $opening); ?>
</section>
