<?php

declare(strict_types=1);

namespace CustomerSuite;

use DateTimeImmutable;
use DateTimeZone;

final class FieldBilling
{
    public function __construct(private readonly Database $db)
    {
    }

    public function decide(Access $actor,int $company,string $action,array $data):array
    {
        $portal=new RepairPortal($this->db);
        return $this->db->transaction(function () use ($actor,$company,$action,$data,$portal):array {
            $ticket=$data['ticket_id'];
            $case=$portal->readable($actor,$company,$ticket,true);
            if ($action==='field.void' || $action==='field.review') {
                $actor->allow($company,'manager');
            } else {
                (new ServiceAssets($this->db))->portalAsset($actor,$company,$case['asset_id'],true);
            }
            if ($action==='field.void') {return $this->void($actor,$case,$data['reason']);}
            $visit=(new FieldVisits($this->db))->latest($company,$ticket);
            if ($visit['id']!=$data['visit_id']) {throw new BusinessError('完工清单已更新，请重新核对。',409);}
            if ($action==='field.dispute') {
                if ($case['stage']!=='submitted') {throw new BusinessError('当前没有待签收的清单。',409);}
                $this->note($actor,$case,'客户异议',$data['reason']);
                $this->db->run("UPDATE asset_service_cases SET stage='disputed' WHERE company_id=? AND ticket_id=?",[$company,$ticket]);
                return ['ticket_id'=>$ticket,'stage'=>'disputed'];
            }
            if ($action==='field.review') {
                if ($case['stage']!=='disputed') {throw new BusinessError('当前没有待复核的异议。',409);}
                $credit=Money::minor($data['credit'],'复核减免',$case['entitlement']['currency']);
                $amount=$this->amounts($case);
                if ($credit>$amount['gross']-$amount['covered']) {throw new BusinessError('复核减免超过应收金额。',409);}
                $this->note($actor,$case,'复核结论',$data['reason']);
                $this->db->run("UPDATE asset_service_cases SET stage='submitted',review_credit_minor=? WHERE company_id=? AND ticket_id=?",[$credit,$company,$ticket]);
                return ['ticket_id'=>$ticket,'stage'=>'submitted','review_credit_minor'=>$credit];
            }
            $charge=$this->original($case);
            if ($case['stage']==='accepted' && $charge && $visit['accepted_at']!==null) {
                return ['ticket_id'=>$ticket,'charge_id'=>$charge['id'],'amount_minor'=>$charge['amount_minor'],'stage'=>'accepted'];
            }
            if ($case['stage']!=='submitted' || $visit['submitted_at']===null) {throw new BusinessError('仅可签收已提交且无待复核异议的清单。',409);}
            if (!$charge) {
                $amount=$this->amounts($case);
                $discount=$amount['covered']+$case['review_credit_minor'];
                $charge=$this->post($actor,$case,'charge',null,$amount['gross'],$discount,$amount);
            }
            $this->db->run("UPDATE asset_service_cases SET stage='accepted',entitlement_state=IF(covers_labor,'consumed','uncovered') WHERE company_id=? AND ticket_id=?",[$company,$ticket]);
            $this->db->run('UPDATE field_visits SET accepted_at=UTC_TIMESTAMP(6),accepted_by=? WHERE id=?',[$actor->userId,$visit['id']]);
            return ['ticket_id'=>$ticket,'stage'=>'accepted','charge_id'=>$charge['id'],'amount_minor'=>$charge['amount_minor']];
        });
    }

    private function amounts(array $case):array
    {
        $v=$this->db->row('SELECT SUM(labor_minor) AS labor,SUM(parts_minor) AS parts FROM field_visits WHERE company_id=? AND ticket_id=? AND submitted_at IS NOT NULL',[$case['company_id'],$case['ticket_id']]);
        $labor=(int)$v['labor'];$parts=(int)$v['parts'];
        if ($labor+$parts>Money::MAX_MINOR) {throw new BusinessError('报修单累计费用超过金额上限。');}
        return ['gross'=>$labor+$parts,'labor'=>$labor,'parts'=>$parts,'covered'=>$case['covers_labor']?$labor:0,'review_credit'=>(int)$case['review_credit_minor']];
    }

    private function original(array $case):?array
    {
        return $this->db->row("SELECT * FROM field_charges WHERE company_id=? AND ticket_id=? AND kind='charge'",[$case['company_id'],$case['ticket_id']]);
    }

    private function post(Access $actor,array $case,string $kind,?int $original,int $gross,int $discount,array $detail):array
    {
        $sub=$case['entitlement']['subscription_id'];
        $zone='UTC';
        if ($sub!==null) {
            $record=$this->db->row('SELECT billing_timezone FROM subscriptions WHERE company_id=? AND id=? FOR UPDATE',[$case['company_id'],$sub]);
            $zone=$record['billing_timezone'];
        }
        $now=$this->db->row('SELECT UTC_TIMESTAMP(6) AS t')['t'];
        $period=(new DateTimeImmutable($now,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($zone))->format('Y-m');
        $id=$this->db->insert('INSERT INTO field_charges(company_id,ticket_id,agreement_id,subscription_id,kind,original_id,gross_minor,discount_minor,amount_minor,currency,detail,issued_by,issued_at,billing_period)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[$case['company_id'],$case['ticket_id'],$case['agreement_id'],$sub,$kind,$original,$gross,$discount,$gross-$discount,$case['entitlement']['currency'],Input::json($detail),$actor->userId,$now,$period]);
        return ['id'=>$id,'amount_minor'=>$gross-$discount];
    }

    private function void(Access $actor,array $case,string $reason):array
    {
        $company=$case['company_id'];$ticket=$case['ticket_id'];
        if ($case['stage']!=='void') {
            $original=$this->original($case);
            $this->note($actor,$case,'作废',$reason);
            if ($original) {$this->post($actor,$case,'reversal',$original['id'],-$original['gross_minor'],-$original['discount_minor'],['reason'=>$reason,'original_id'=>$original['id']]);}
            $this->db->run("UPDATE asset_service_cases SET stage='void',entitlement_state=IF(covers_labor,'released','uncovered') WHERE company_id=? AND ticket_id=?",[$company,$ticket]);
        }
        $credit=$this->db->row("SELECT id,original_id,amount_minor FROM field_charges WHERE company_id=? AND ticket_id=? AND kind='reversal'",[$company,$ticket]);
        return ['ticket_id'=>$ticket,'stage'=>'void','reversal'=>$credit];
    }

    private function note(Access $actor,array $case,string $kind,string $reason):void
    {
        $this->db->run('INSERT INTO repair_messages(company_id,ticket_id,author_id,body) VALUES(?,?,?,?)',[$case['company_id'],$case['ticket_id'],$actor->userId,$kind.' · '.Input::text($reason,'事由',400)]);
    }
}
