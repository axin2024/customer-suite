<?php
declare(strict_types=1);
$usage = $result['usage'];
$usageBase = $base+['date'=>$result['date']];
$filters = $usage['filters'];
$listing = $usageBase+$filters;
if (isset($query['usage_before_at'],$query['usage_before_id'])) {
    $listing += ['usage_before_at'=>$query['usage_before_at'],'usage_before_id'=>$query['usage_before_id']];
}
$labels = ['accepted'=>'已入账','duplicate'=>'重复投递','conflict'=>'待核查差异'];
?>
<section class="panel table-panel" id="usage-events"><h2>计量接收记录</h2>
<form class="usage-event-filters" method="get" action="/#usage-events">
<?php foreach ($usageBase as $key=>$value): ?><input type="hidden" name="<?= e($key) ?>" value="<?= e($value) ?>"><?php endforeach; ?>
<div class="form-grid">
<label>发生日（UTC） <input type="date" name="usage_day" value="<?= e($filters['usage_day'] ?? '') ?>"></label>
<label>来源 <input name="usage_source" maxlength="64" value="<?= e($filters['usage_source'] ?? '') ?>"></label>
<label>事件号 <input name="usage_event" maxlength="128" value="<?= e($filters['usage_event'] ?? '') ?>"></label>
<label>受理结果 <select name="disposition">
<?php foreach (['all'=>'全部']+$labels as $key=>$label): ?>
<option value="<?= e($key) ?>"<?= $filters['disposition']===$key ? ' selected' : '' ?>><?= e($label) ?></option>
<?php endforeach; ?></select></label></div>
<div><button>筛选事件</button> <a href="<?= e(url($usageBase)) ?>#usage-events">清空筛选</a></div>
</form>
<?php if (!$usage['events']): ?><p>没有符合条件的来源事件。</p><?php endif; ?>
<div class="usage-event-cards">
<?php foreach ($usage['events'] as $event):
    $isSelected = $usage['selected'] && $event['event_source']===$usage['selected']['source'] && $event['source_event_id']===$usage['selected']['event'];
    $receiptLink = $listing+['receipt_source'=>$event['event_source'],'receipt_event'=>$event['source_event_id']];
?>
<section class="panel usage-event-card" aria-label="<?= e($event['event_source'].' / '.$event['source_event_id']) ?>">
<h3><?= e($event['event_source'].' / '.$event['source_event_id']) ?></h3>
<p>最近发生 <?= e($event['occurred_at']) ?> UTC</p>
<?php if ($event['usage_id'] !== null): ?><p>用量 #<?= e($event['usage_id']) ?> · 计费期间 <?= e($event['billing_period']) ?></p>
<?php else: ?><p>当前订阅无对应入账</p><?php endif; ?>
<p>已入账 <?= e($event['accepted']) ?> · 重复投递 <?= e($event['duplicate']) ?> · 差异 <?= e($event['conflict']) ?></p>
<?php if ($isSelected): ?><a href="<?= e(url($listing)) ?>#usage-events">收起处理回执</a>
<?php else: ?><a href="<?= e(url($receiptLink)) ?>#usage-event-result">展开处理回执</a><?php endif; ?>
</section>
<?php endforeach; ?></div>
<?php if ($usage['next']): ?><a href="<?= e(url($usageBase+$filters+$usage['next'])) ?>#usage-events">更早发生的事件</a><?php endif; ?>
</section>
<?php if ($selected = $usage['selected']): ?>
<section class="panel table-panel" id="usage-event-result" tabindex="-1" aria-labelledby="usage-event-heading">
<h2 id="usage-event-heading"><?= e($selected['source'].' / '.$selected['event']) ?> 的处理回执</h2>
<div class="usage-event-cards">
<?php foreach ($selected['items'] as $attempt):
    $submitted = json_decode($attempt['payload'],true,flags:JSON_THROW_ON_ERROR);
    $label = $attempt['reviewer_id']===null ? $labels[$attempt['disposition']] : '已核查差异';
?>
<section class="panel usage-event-card" aria-label="<?= e($label.' #'.$attempt['id']) ?>">
<h3><?= e($label) ?> #<?= e($attempt['id']) ?></h3>
<p>请求 <?= e($attempt['request_key']) ?> · 事件发生 <?= e($attempt['event_occurred_at']) ?> UTC</p>
<p><?= e($submitted['metric']) ?> · 提交 <?= e($submitted['units']) ?> 单位</p>
<?php if ($attempt['usage_id'] !== null): ?><p>用量 #<?= e($attempt['usage_id']) ?> · 计费期间 <?= e($attempt['billing_period']) ?></p><?php endif; ?>
<?php if ($attempt['reviewer_id']!==null): ?><p>核查结论 <?= e($attempt['reason']) ?></p>
<?php elseif ($attempt['disposition']==='conflict' && $actor->has($chosen,'manager','meter')):
    formPanel('处理差异',$csrf,'usage.review','确认保留原始用量',static fn()=>field('reason','核查结论'),['id'=>$result['subscription_id'],'attempt_id'=>$attempt['id']]);
endif; ?>
</section>
<?php endforeach; ?></div>
<?php if ($selected['next_before']): ?>
<a href="<?= e(url($listing+['receipt_source'=>$selected['source'],'receipt_event'=>$selected['event'],'receipt_before'=>$selected['next_before']])) ?>#usage-event-result">更早的处理回执</a>
<?php endif; ?>
<a href="<?= e(url($listing)) ?>#usage-events">返回计量接收记录</a>
</section>
<?php endif; ?>
