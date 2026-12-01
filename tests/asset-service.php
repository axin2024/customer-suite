<?php

declare(strict_types=1);

use CustomerSuite\Access;
use CustomerSuite\Accounts;
use CustomerSuite\Contacts;
use CustomerSuite\Identity;
use CustomerSuite\Operations;
use CustomerSuite\Receipts;
use CustomerSuite\RepairPortal;
use CustomerSuite\ServiceAssets;

require __DIR__.'/bootstrap.php';
require __DIR__.'/SubscriptionFixture.php';
require __DIR__.'/subscription-race.php';

$tag=bin2hex(random_bytes(5));
$identity=new Identity($db);
$password='Test-'.bin2hex(random_bytes(20));
$root=$db->row('SELECT id FROM users WHERE is_admin=1 ORDER BY id LIMIT 1');
$admin=new Access($db,$root['id']??$identity->bootstrap('管理员',$tag.'@example.test',$password));
$company=$identity->addCompany($admin,'PORTAL-'.$tag,'设备服务');
$ops=new Operations($db);
$write=fn(Access $actor,string $action,array $data):array=>$ops->execute($actor,$company,$action,bin2hex(random_bytes(16)),$data)['result'];
$accounts=new Accounts($db);
$account=$accounts->create($admin,$company,['name'=>'设备客户 '.$tag])['id'];
$makeUser=function(string $role,string $name)use($identity,$admin,$company,$tag,$db,$password):Access{
    $id=$identity->addUser($admin,$name,$name.'.'.$tag.'@example.test',$password);
    $identity->membership($admin,$company,$id,$role,true);
    return new Access($db,$id);
};
$setClock=fn(string $at)=>$db->run('SET timestamp='.(new DateTimeImmutable($at))->getTimestamp());
$setClock('2027-02-20T12:00:00Z');
try {
    $open=signedSubscriptionPlanFixture($db,$admin,$company,$account,$tag,10,'CNY','MAINT','100.00');
    $agreement=$open['agreement_id'];
    $write($admin,'pilot.backfill',['limit'=>10]);
    $write($admin,'pilot.change',['version'=>0,'state'=>'active']);
    $sub=$write($admin,'subscription.open',$open+['service_company_id'=>$company,'service_account_id'=>$account])['subscription_id'];
    $calendar=$write($admin,'service.calendar',['code'=>'OFFICE','name'=>'工作日','timezone'=>'Asia/Shanghai','week'=>array_fill_keys(range(1,5),[['09:00','17:00']]),'exceptions'=>[]]);
    $write($admin,'service.policy',['service_level'=>'priority','effective_from'=>'2027-02-01T00:00:00Z','calendar_id'=>$calendar['id'],
        'limits'=>array_fill_keys(['P1','P2','P3','P4'],['response'=>120,'resolution'=>960]),'pause_for_customer'=>true]);
    $queue=$write($admin,'service.queue',['code'=>'VISIT','name'=>'现场服务']);
    $write($admin,'service.route',['category'=>'incident','queue_id'=>$queue['id']]);
    $write($admin,'asset.terms',['agreement_id'=>$agreement,'revision'=>0,'starts_on'=>'2027-03-01','ends_on'=>'2027-12-31','region'=>'上海','free_visits'=>2,'labor_fee'=>'200.00','subscription_id'=>$sub]);
    $addAsset=fn(string $serial,string $until)=>$write($admin,'asset.register',['agreement_id'=>$agreement,'serial_no'=>$serial,'region'=>'上海','skill'=>'电机','active_until'=>$until])['id'];
    $asset=$addAsset('A-'.$tag,'2027-12-31');
    $expired=$addAsset('B-'.$tag,'2027-03-01');
    $createContact=function(string $name,int $account,bool $orgAdmin)use($makeUser,$db,$admin,$company,$write):Access{
        $user=$makeUser('subscriber',$name);
        $contact=(new Contacts($db))->save($admin,$company,$account,['name'=>$name,'job_title'=>'设备联系人']);
        $write($admin,'portal.bind',['contact_id'=>$contact['id'],'user_id'=>$user->userId,'org_admin'=>$orgAdmin]);
        return $user;
    };
    $org=$createContact('owner',$account,true);
    $alice=$createContact('alice',$account,false);
    $bob=$createContact('bob',$account,false);
    $other=$createContact('other',$accounts->create($admin,$company,['name'=>'其他客户 '.$tag])['id'],true);
    $allow=fn(Access $issuer,Access $user,int $asset,bool $flag)=>$write($issuer,'asset.grant',['asset_id'=>$asset,'user_id'=>$user->userId,'allowed'=>$flag]);
    $allow($org,$alice,$asset,true);$allow($org,$bob,$expired,true);
    rejects(404,fn()=>$allow($org,$other,$asset,true),'Only same-account contacts may be delegated.');
    rejects(403,fn()=>$allow($alice,$bob,$asset,true),'Only customer administrators can delegate.');
    $assets=new ServiceAssets($db);
    same([$asset],array_column($assets->visible($alice,$company),'id'),'Alice only sees asset A.');
    same([$expired],array_column($assets->visible($bob,$company),'id'),'Bob only sees asset B.');
    $setClock('2027-03-05T16:00:00+08:00');
    $request=fn(int $id,string $key)=>['asset_id'=>$id,'external_id'=>$key,'title'=>'电机异响','description'=>'启动后一分钟出现异响'];
    $first=$write($alice,'portal.repair',$request($asset,'one'));
    $replay=$write($alice,'portal.repair',$request($asset,'one'));
    same($first['id'],$replay['id'],'External retry uses same ticket.');
    $second=$write($alice,'portal.repair',$request($asset,'two'));
    $third=$write($alice,'portal.repair',$request($asset,'three'));
    $fourth=$write($bob,'portal.repair',$request($expired,'four'));
    same(1,$first['entitlement']['remaining_after'],'First free allowance reserved.');
    same('2027-03-08 02:00:00.000000',$first['clocks']['response']['deadline_at'],'Friday 16:00 + two working hours is Monday 10:00 Asia/Shanghai.');
    same(0,$second['entitlement']['remaining_after'],'Two visits use both allowances.');
    same('quota_exhausted',$third['entitlement']['reason'],'Third visit is chargeable.');
    same(20000,$third['entitlement']['estimated_payable_minor'],'Estimate in CNY fen.');
    same('asset_expired',$fourth['entitlement']['reason'],'Expired equipment cannot use allowance.');
    rejects(404,fn()=>$write($bob,'portal.repair',$request($asset,'forbidden')),'Cannot report unassigned equipment.');
    $png='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+iQn0AAAAASUVORK5CYII=';
    $message=$write($alice,'repair.message',['ticket_id'=>$first['id'],'body'=>'铭牌照片','file_name'=>'plate.png','file_base64'=>$png]);
    $portal=new RepairPortal($db);
    $file=$portal->attachment($alice,$company,$first['id'],$message['id']);
    same(base64_decode($png),$file['file_bytes'],'Download returns exact uploaded image bytes.');
    same(hash('sha256',$file['file_bytes']),$message['sha256'],'Image digest matches.');
    rejects(404,fn()=>$portal->attachment($bob,$company,$first['id'],$message['id']),'Same-account contact outside asset grant cannot download.');
    rejects(404,fn()=>$portal->record($other,$company,$first['id']),'Another customer cannot read the case.');
    $ops->execute($alice,$company,'portal.repair','revoke-check',$request($asset,'one'));
    $allow($org,$alice,$asset,false);
    rejects(404,fn()=>(new Receipts($db))->read($alice,$company,'revoke-check'),'Revoked asset also blocks reading an old receipt.');
    $allow($org,$alice,$asset,true);
    $setClock('2027-03-08T10:01:00+08:00');
    $supervisor=$makeUser('manager','duty');
    $engineer=$makeUser('delivery','engineer');
    $write($admin,'field.duty',['queue_id'=>$queue['id'],'supervisor_id'=>$supervisor->userId]);
    $write($admin,'ticket.sweep',[]);
    $write($admin,'ticket.sweep',[]);
    same(1,(int)$db->row('SELECT COUNT(*) AS n FROM service_escalations WHERE company_id=? AND ticket_id=?',[$company,$first['id']])['n'],'Repeated sweep escalates once.');
    same($supervisor->userId,$db->row('SELECT supervisor_id FROM service_escalations WHERE company_id=? AND ticket_id=?',[$company,$first['id']])['supervisor_id'],'Overdue response reaches the duty supervisor.');
    $write($supervisor,'field.shift',['engineer_id'=>$engineer->userId,'region'=>'上海','skill'=>'电机','start_at'=>'2027-03-08T00:00:00Z','end_at'=>'2027-03-10T00:00:00Z']);
    $schedule=fn($ticket,$start,$end,$reason=null)=>$write($supervisor,'field.schedule',['ticket_id'=>$ticket['id'],'engineer_id'=>$engineer->userId,'start_at'=>$start,'end_at'=>$end,'reason'=>$reason]);
    $bill=fn()=>$write($admin,'billing.draft',['id'=>$sub,'period'=>'2027-03'])['total_minor'];
    $baseline=$bill();
    $complete=function($visit) use ($engineer,$write):void {
        $visit=['ticket_id'=>$visit['ticket_id'],'visit_id'=>$visit['visit_id']];
        $write($engineer,'field.checkin',$visit+['place'=>'现场机房']);
        $write($engineer,'field.submit',$visit+['work_minutes'=>60,'work_notes'=>'更换备件并试运行','parts'=>[['item'=>'接头','quantity'=>2,'unit_price'=>'30.00']]]);
    };
    foreach ([$first,$second,$third,$fourth] as $i=>$ticket) {
        $start=sprintf('2027-03-08T%02d:00:00Z',3+$i);
        $end=sprintf('2027-03-08T%02d:00:00Z',4+$i);
        $setClock($start);
        $visit=$schedule($ticket,$start,$end);
        if (!$i) {rejects(409,fn()=>$schedule($second,$start,$end),'Conflicting appointments are refused.');}
        $complete($visit);
        $client=$i===3?$bob:$alice;
        $sign=['ticket_id'=>$ticket['id'],'visit_id'=>$visit['visit_id']];
        if (!$i) {
            same($baseline,$bill(),'Unsigned work has no billing effect.');
            $write($client,'field.dispute',$sign+['reason'=>'请复核零件数量']);
            rejects(409,fn()=>$write($client,'field.accept',$sign),'Disputed work requires review.');
            $write($supervisor,'field.review',$sign+['reason'=>'两件已核实','credit'=>'0.00']);
            $race=['user'=>$client->userId,'company'=>$company,'action'=>'field.accept','data'=>$sign];
            [$one,$two]=concurrentSubscriptionRequests(['key'=>'sign-first']+$race,['key'=>'sign-second']+$race);
            same($one['charge_id'],$two['charge_id'],'Simultaneous signatures from independent sessions post one charge.');
        }
        $charge=$write($client,'field.accept',$sign);
        if (!$i) {
            $firstCharge=$charge;
            same(6000,$charge['amount_minor'],'Two parts at 30 CNY each, labor waived.');
            same($charge['charge_id'],$write($client,'field.accept',$sign)['charge_id'],'Repeated customer signature returns the original charge.');
            same($baseline+6000,$bill(),'Native subscription statement increased by exactly 60 CNY.');
        }
    }
    $setClock('2027-03-09T03:00:00Z');
    $revisit=$schedule($first,'2027-03-09T03:00:00Z','2027-03-09T04:00:00Z','接头松动');
    $complete($revisit);
    $write($alice,'field.accept',['ticket_id'=>$first['id'],'visit_id'=>$revisit['visit_id']]);
    same(2,count($portal->record($alice,$company,$first['id'])['visits']),'Return visit retains the original work record.');
    $setClock('2027-03-16T12:00:00Z');
    $review=(new CustomerSuite\FieldReview($db))->report($supervisor,$company,$agreement);
    same([4,3,75.0],[$review['completed'],$review['first_fix_count'],$review['first_fix_percent']],'Four mature original visits, one revisited.');
    same('接头松动',$review['tickets'][0]['revisits'][0]['reason'],'Rate drills down to original ticket and observed cause.');
    $success=$makeUser('success','renewals');
    $write($supervisor,'success.assign',['agreement_id'=>$agreement,'agreement_version'=>1,'owner_id'=>$success->userId,'reason'=>'负责续约']);
    $renewal=$write($supervisor,'renewal.scan',['as_of'=>'2027-12-01','window_days'=>31])['items'][0]['id'];
    $write($success,'field.attach',['agreement_id'=>$agreement,'renewal_id'=>$renewal,'days'=>7]);
    $attached=(new CustomerSuite\Renewals($db))->detail($success,$company,$renewal,0)['field_review'];
    same([$agreement,4,75],[$attached['agreement_id'],$attached['completed'],$attached['first_fix_percent']],'Renewal owner reads frozen service facts.');
    same($first['id'],$portal->record($success,$company,$first['id'])['ticket_id'],'The contract owner can inspect the original service case.');
    rejects(403,fn()=>(new CustomerSuite\FieldReview($db))->report($other,$company,$agreement),'External account cannot export a contract review.');
    $prior=$bill();
    $credit=$write($supervisor,'field.void',['ticket_id'=>$first['id'],'reason'=>'作废原服务单'])['reversal'];
    same([$firstCharge['charge_id'],-6000],[$credit['original_id'],$credit['amount_minor']],'Credit references the original signed amount.');
    same($prior-6000,$bill(),'Reversal changes native statement exactly once.');
    if ($fixture=getenv('CRM_FIELD_BROWSER_FIXTURE')) {
        $write($supervisor,'field.shift',['engineer_id'=>$engineer->userId,'region'=>'上海','skill'=>'电机','start_at'=>'2027-03-17T00:00:00Z','end_at'=>'2027-03-19T00:00:00Z']);
        file_put_contents($fixture,json_encode(compact('tag','password','company','asset','agreement','renewal'),JSON_THROW_ON_ERROR));
    }
    done('Asset visits, portal authorization, working time, settlement and first fix');
} finally {
    $db->run('SET timestamp=DEFAULT');
}
