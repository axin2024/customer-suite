<?php

declare(strict_types=1);

$base=['company'=>$chosen,'view'=>'field-service'];
$labels=['received'=>'待派工','scheduled'=>'已预约','onsite'=>'服务中','submitted'=>'待客户签收','disputed'=>'异议待复核','accepted'=>'已签收','void'=>'已作废'];
$case=$result['record'];
$manager=$result['manager'];
$assetOptions=array_column($result['assets'],'serial_no','id');
$money=static fn($minor,$currency)=>CustomerSuite\Money::format((int)$minor,$currency).' '.$currency;
if (!$case):
?>
<section class="panel"><h2>报修记录</h2>
<?php if (!$result['tickets']): ?><p class="empty">当前没有可查看的报修单。</p><?php endif; ?>
<?php foreach ($result['tickets'] as $item): ?><p><a href="<?= e(url($base+['id'=>$item['ticket_id']])) ?>">#<?= e($item['ticket_id']) ?> <?= e($item['title']) ?></a> · <?= e($item['serial_no']) ?> · <?= e($labels[$item['stage']]) ?></p><?php endforeach; ?>
<?php if ($result['more']): ?><a href="<?= e(url($base+['before'=>end($result['tickets'])['ticket_id']])) ?>">更早的报修单</a><?php endif; ?>
</section>
<?php
if ($assetOptions) {
    formPanel('按设备报修',$csrf,'portal.repair','提交报修',static function () use ($assetOptions) {
        selectField('asset_id','设备序列号',$assetOptions); field('title','故障名称'); textAreaField('description','故障现象');
    },['external_id'=>bin2hex(random_bytes(12))]);
}
if ($manager || !empty($result['contact']['org_admin'])) {
    formPanel('委托设备报修权限',$csrf,'asset.grant','保存授权',static function () use ($assetOptions) {
        if ($assetOptions) {selectField('asset_id','授权设备',$assetOptions);} else {field('asset_id','设备编号','number');}
        field('user_id','同一客户的门户用户编号','number'); selectField('allowed','权限',[1=>'允许报修',0=>'撤回授权']);
    });
}
if ($actor->has($chosen,'manager','sales')) {
    formPanel('设置合同上门权益',$csrf,'asset.terms','保存权益',static function () {
        field('agreement_id','合同编号','number');field('revision','当前权益版本（首次填 0）','text',true,'0');field('region','覆盖地区');
        field('starts_on','生效日','date');field('ends_on','终止日','date');field('free_visits','共享免费上门次数');field('labor_fee','每小时工费');
        field('subscription_id','关联订阅账单编号','number',false);
    });
    formPanel('登记服务设备',$csrf,'asset.register','保存设备',static function () {
        field('agreement_id','合同编号','number');field('serial_no','设备序列号');field('region','所在地区');field('skill','所需维修技能');field('active_until','设备保障到期日','date');
    });
}
if ($manager) {
    formPanel('绑定客户门户账号',$csrf,'portal.bind','保存联系人',static function () {
        field('contact_id','客户联系人编号','number');field('user_id','门户用户编号','number');selectField('org_admin','客户内权限',[0=>'普通联系人',1=>'组织管理员']);
    });
    formPanel('配置值班主管',$csrf,'field.duty','保存值班安排',static function () {
        field('queue_id','服务队列编号','number');field('supervisor_id','主管用户编号','number');
    });
    formPanel('登记工程师班次',$csrf,'field.shift','保存班次',static function () {
        field('engineer_id','工程师编号','number');field('region','服务地区');field('skill','维修技能');field('start_at','开始时间（含时区）');field('end_at','结束时间（含时区）');
    });
}
if ($actor->has($chosen,'manager','success')): ?>
<section class="panel"><h2>合同服务复盘</h2><form method="get"><input type="hidden" name="view" value="field-service"><input type="hidden" name="company" value="<?= e($chosen) ?>">
<label>合同编号<input type="number" name="agreement" min="1" required value="<?= e($query['agreement']??'') ?>"></label>
<label>完工后观察天数<input type="number" name="days" min="1" max="90" value="<?= e($query['days']??7) ?>"></label><button>查看复盘</button></form>
<?php if ($review=$result['review']): ?><p>一次修复率 <?= e($review['first_fix_percent']===null?'暂无到期样本':$review['first_fix_percent'].'%') ?> · 一次修复 <?= e($review['first_fix_count']) ?> 单 / 观察完成 <?= e($review['completed']) ?> 单 · 逾期 <?= count($review['overdue']) ?> 单</p>
<?php foreach ($review['tickets'] as $t): ?><p><a href="<?= e(url($base+['id'=>$t['ticket_id']])) ?>">#<?= e($t['ticket_id']) ?> <?= e($t['serial_no']) ?></a> · <?= e(implode('、',array_column($t['revisits'],'reason'))?:'无返访') ?></p><?php endforeach; ?>
<?php foreach ($review['amounts'] as $amount): ?><p>服务抵扣 <?= e($money($amount['discount_minor'],$amount['currency'])) ?> · 实收应计 <?= e($money($amount['payable_minor'],$amount['currency'])) ?></p><?php endforeach; ?>
<?php formPanel('把本次复盘附入续约案件',$csrf,'field.attach','附入续约',static fn()=>field('renewal_id','续约案件编号','number'),['agreement_id'=>$review['agreement_id'],'days'=>$review['observation_days']]); endif; ?></section>
<?php endif; else:
$id=['ticket_id'=>$case['ticket_id']];
$visit=end($case['visits'])?:null;
$work=$visit?$id+['visit_id'=>$visit['id']]:[];
$currency=$case['entitlement']['currency'];
$client=array_key_exists($case['asset_id'],$assetOptions);
$technician=$visit && $actor->has($chosen,'delivery') && $actor->userId===$visit['engineer_id'];
?>
<a href="<?= e(url($base)) ?>">← 全部报修记录</a>
<section class="panel"><h2>#<?= e($case['ticket_id']) ?> <?= e($case['title']) ?></h2>
<p><?= e($labels[$case['stage']]) ?> · 设备 <?= e($case['serial_no']) ?> · <?= e($case['region']) ?> · 合同 <?= e($case['reference_no']) ?></p>
<p><?= e($case['description']) ?></p><p><?= $case['covers_labor']?'合同覆盖工费':'预计一小时工费 '.e($money($case['entitlement']['estimated_payable_minor'],$currency)) ?> · 受理后剩余免费上门 <?= e($case['entitlement']['remaining_after']) ?> 次</p>
<?php foreach ($case['clocks'] as $clock): ?><p><?= $clock['kind']==='response'?'首次响应':'解决时限' ?> · <?= e($clock['deadline_at']??'已暂停') ?> UTC</p><?php endforeach; ?>
<p><a href="/export.php?<?= e(http_build_query(['kind'=>'field-service','company'=>$chosen,'ticket'=>$case['ticket_id']])) ?>">导出本单服务记录</a></p></section>
<?php foreach ($case['visits'] as $v): ?><section class="panel"><h2>第 <?= e($v['visit_no']) ?> 次上门 · <?= e($v['engineer']) ?></h2>
<p><?= e($v['start_at']) ?> 至 <?= e($v['end_at']) ?> UTC</p><?php if ($v['revisit_reason']): ?><p>返访原因 · <?= e($v['revisit_reason']) ?></p><?php endif; ?>
<?php if ($v['checked_in_at']): ?><p>签到地点 · <?= e($v['checkin_place']) ?></p><?php endif; ?>
<?php if ($v['submitted_at']): ?><p><?= e($v['work_notes']) ?> · <?= e($v['work_minutes']) ?> 分钟 · 工费 <?= e($money($v['labor_minor'],$currency)) ?> · 备件 <?= e($money($v['parts_minor'],$currency)) ?></p>
<?php foreach (json_decode($v['parts'],true) as $part): ?><p><?= e($part['item']) ?> × <?= e($part['quantity']) ?> · <?= e($money($part['amount_minor'],$currency)) ?></p><?php endforeach; endif; ?></section><?php endforeach; ?>
<?php foreach ($case['charges'] as $charge): ?><p class="panel"><?= $charge['kind']==='charge'?'收费':'冲正' ?> #<?= e($charge['id']) ?> · 抵扣 <?= e($money($charge['discount_minor'],$currency)) ?> · 应收 <?= e($money($charge['amount_minor'],$currency)) ?> <?= $charge['original_id']?' · 原收费 #'.e($charge['original_id']):'' ?></p><?php endforeach; ?>
<?php foreach ($case['messages'] as $m): ?><p class="panel"><?= e($m['author']) ?> · <?= e($m['body']) ?> <?php if ($m['file_name']): ?><a href="/download.php?<?= e(http_build_query(['company'=>$chosen,'ticket'=>$case['ticket_id'],'message'=>$m['id']])) ?>"><?= e($m['file_name']) ?></a><?php endif; ?></p><?php endforeach; ?>
<?php
if (($client||$result['canSchedule']||$technician) && !in_array($case['stage'],['accepted','void'],true)) {
    formPanel('补充报修资料',$csrf,'repair.message','保存补件',static function () {
        textAreaField('body','补充说明');echo '<label>图片（可选，2 MiB 内）<input type="file" name="photo" accept="image/png,image/jpeg"></label>';
    },$id,true);
}
if ($result['canSchedule'] && in_array($case['stage'],['received','accepted','submitted','disputed'],true)) {
    $options=[];
    foreach ($result['shifts'] as $s) {$options[$s['engineer_id']]=$s['display_name'];echo '<p>',e($s['display_name']),' · ',e($s['start_at']),' – ',e($s['end_at']),' UTC</p>';}
    if ($options) {
        formPanel($visit?'安排返访':'安排上门',$csrf,'field.schedule','确认预约',static function () use ($options,$visit) {
            selectField('engineer_id','匹配的工程师',$options);field('start_at','预约开始时间（含时区）');field('end_at','预约结束时间（含时区）');if ($visit) {field('reason','返访原因');}
        },$id);
    } else {echo '<p class="empty">尚无地区和技能匹配的可用班次。</p>';}
}
if ($technician && $case['stage']==='scheduled') {formPanel('现场签到',$csrf,'field.checkin','签到',static fn()=>field('place','签到地点'),$work);}
if ($technician && $case['stage']==='onsite') {
    formPanel('交回完工清单',$csrf,'field.submit','提交完工',static function () {
        field('work_minutes','工作分钟','number');textAreaField('work_notes','维修结果'); ?>
        <div data-repeat="parts" data-repeat-min="0" data-repeat-max="100"><div data-repeat-rows></div>
        <template data-repeat-template><div data-repeat-row><label>备件名称<input data-repeat-field="item" required></label><label>数量<input type="number" min="1" data-repeat-field="quantity" required></label><label>单价<input data-repeat-field="unit_price" required></label><button type="button" data-repeat-remove>移除备件</button></div></template>
        <button type="button" data-repeat-add>增加备件</button></div><?php
    },$work);
}
if ($client && $case['stage']==='submitted') {
    formPanel('签收完工清单',$csrf,'field.accept','确认签收',static fn()=>null,$work);
    formPanel('提出费用或维修异议',$csrf,'field.dispute','提交异议',static fn()=>field('reason','异议原因'),$work);
}
if ($manager && $case['stage']==='disputed') {
    formPanel('复核客户异议',$csrf,'field.review','交回客户签收',static function () {field('reason','复核结论');field('credit','追加减免金额','text',true,'0.00');},$work);
}
if ($manager && $case['stage']!=='void') {formPanel('作废报修单',$csrf,'field.void','作废并冲正',static fn()=>field('reason','作废原因'),$id);}
endif;
