<?php

declare(strict_types=1);

namespace CustomerSuite;

final class FieldVisits
{
    private readonly RepairPortal $portal;

    public function __construct(private readonly Database $db)
    {
        $this->portal=new RepairPortal($db);
    }

    public function duty(Access $actor,int $company,array $data): array
    {
        $actor->allow($company,'manager');
        $actor->eligible($company,$data['supervisor_id'],'manager');
        if (!$this->db->row('SELECT id FROM service_queues WHERE company_id=? AND id=?',[$company,$data['queue_id']])) {
            throw new BusinessError('未找到服务队列。',404);
        }
        $this->db->run('INSERT INTO service_duty_supervisors(company_id,queue_id,supervisor_id) VALUES(?,?,?) AS incoming
            ON DUPLICATE KEY UPDATE supervisor_id=incoming.supervisor_id',[$company,$data['queue_id'],$data['supervisor_id']]);
        return $data;
    }

    public function shift(Access $actor,int $company,array $data): array
    {
        $actor->allow($company,'manager');
        $actor->eligible($company,$data['engineer_id'],'delivery');
        [$start,$end]=$this->range($data);
        $this->db->run('INSERT INTO field_engineers(company_id,user_id) VALUES(?,?) ON DUPLICATE KEY UPDATE user_id=user_id',[$company,$data['engineer_id']]);
        $id=$this->db->insert('INSERT INTO field_shifts(company_id,engineer_id,region,skill,start_at,end_at) VALUES(?,?,?,?,?,?)',
            [$company,$data['engineer_id'],Input::text($data['region'],'服务地区',96),Input::text($data['skill'],'技能',64),$start,$end]);
        return ['id'=>$id,'engineer_id'=>$data['engineer_id'],'start_at'=>$start,'end_at'=>$end];
    }

    private function range(array $data): array
    {
        $start=Input::instant($data['start_at']);$end=Input::instant($data['end_at']);
        if ($start >= $end) {throw new BusinessError('结束时间必须晚于开始时间。');}
        return [$start,$end];
    }

    public function schedule(Access $actor,int $company,array $data): array
    {
        $actor->allow($company,'manager','service');
        [$start,$end]=$this->range($data);
        return $this->db->transaction(function () use ($actor,$company,$data,$start,$end): array {
            $case=$this->portal->readable($actor,$company,$data['ticket_id'],true);
            if (!$actor->has($company,'manager') && !(new ServiceSettings($this->db))->canWork($company,$case['agreement_id'],$actor->userId,true)) {
                throw new BusinessError('当前人员未获合同派工授权。',403);
            }
            if (in_array($case['ticket_state'],['review','waiting','closed'],true) || !in_array($case['stage'],['received','accepted','submitted','disputed'],true)) {
                throw new BusinessError('当前工单状态不能派工。',409);
            }
            $actor->eligible($company,$data['engineer_id'],'delivery');
            $engineer=$data['engineer_id'];
            $guard=$this->db->row('SELECT user_id FROM field_engineers WHERE company_id=? AND user_id=? FOR UPDATE',[$company,$engineer]);
            if (!$guard || !$this->db->row('SELECT id FROM field_shifts WHERE company_id=? AND engineer_id=? AND region=? AND skill=? AND start_at<=? AND end_at>=? LIMIT 1',
                    [$company,$engineer,$case['region'],$case['skill'],$start,$end])) {
                throw new BusinessError('工程师的地区、技能或可用时间不匹配。',409);
            }
            $busy=$this->db->row("SELECT v.id FROM field_visits v JOIN asset_service_cases c ON c.company_id=v.company_id AND c.ticket_id=v.ticket_id
                WHERE v.company_id=? AND v.engineer_id=? AND v.start_at<? AND v.end_at>? AND c.stage<>'void' LIMIT 1",[$company,$engineer,$end,$start]);
            if ($busy) {throw new BusinessError('工程师在该时段已有派工。',409);}
            $sequence=(int)$this->db->row('SELECT COALESCE(MAX(visit_no),0)+1 AS n FROM field_visits WHERE company_id=? AND ticket_id=?',[$company,$case['ticket_id']])['n'];
            $reason=$sequence===1 ? null : Input::text($data['reason']??null,'返访原因',400);
            $id=$this->db->insert('INSERT INTO field_visits(company_id,ticket_id,visit_no,engineer_id,start_at,end_at,revisit_reason) VALUES(?,?,?,?,?,?,?)',
                [$company,$case['ticket_id'],$sequence,$engineer,$start,$end,$reason]);
            $this->stage($company,$case['ticket_id'],'scheduled');
            return ['ticket_id'=>$case['ticket_id'],'visit_id'=>$id,'visit_no'=>$sequence];
        });
    }

    public function engineer(Access $actor,int $company,array $data,bool $submit): array
    {
        $actor->allow($company,'delivery');
        return $this->db->transaction(function () use ($actor,$company,$data,$submit): array {
            $ticket=$data['ticket_id'];
            $case=$this->portal->readable($actor,$company,$ticket,true);
            $visit=$this->latest($company,$ticket);
            if ($visit['id']!=$data['visit_id'] || $visit['engineer_id']!=$actor->userId) {throw new BusinessError('未找到当前工程师的派工。',404);}
            if (!$submit) {
                if ($case['stage']!=='scheduled') {throw new BusinessError('该次派工无法签到。',409);}
                $this->db->run('UPDATE field_visits SET checked_in_at=UTC_TIMESTAMP(6),checkin_place=? WHERE id=?',
                    [Input::text($data['place'],'签到地点',180),$visit['id']]);
                $this->stage($company,$ticket,'onsite');
            } else {
                if ($case['stage']!=='onsite') {throw new BusinessError('签到后才能提交工单。',409);}
                $minutes=Input::integer($data['work_minutes'],'实际工作分钟',1,10080);
                $parts=[];$sum=0;
                if (!array_is_list($data['parts']) || count($data['parts'])>100) {throw new BusinessError('备件清单最多 100 行。');}
                foreach ($data['parts'] as $part) {
                    if (!is_array($part)) {throw new BusinessError('备件格式无效。');}
                    $name=Input::text($part['item']??null,'备件名称',120);
                    $qty=Input::integer($part['quantity']??null,'备件数量',1,10000);
                    $unit=Money::minor($part['unit_price']??null,'备件单价',$case['entitlement']['currency']);
                    $sum+=$qty*$unit;
                    if ($sum>Money::MAX_MINOR) {throw new BusinessError('备件总额超过上限。');}
                    $parts[]=['item'=>$name,'quantity'=>$qty,'unit_minor'=>$unit,'amount_minor'=>$qty*$unit];
                }
                $labor=intdiv($case['entitlement']['labor_minor']*$minutes+30,60);
                if ($labor+$sum>Money::MAX_MINOR) {throw new BusinessError('完工金额超过上限。');}
                $this->db->run('UPDATE field_visits SET submitted_at=UTC_TIMESTAMP(6),work_notes=?,work_minutes=?,parts=?,labor_minor=?,parts_minor=? WHERE id=?',
                    [Input::text($data['work_notes'],'完工说明',2000),$minutes,Input::json($parts),$labor,$sum,$visit['id']]);
                $this->stage($company,$ticket,'submitted');
            }
            (new ServiceTickets($this->db))->fieldProgress($actor,$company,$ticket,$visit['id'],$submit);
            return ['ticket_id'=>$ticket,'visit_id'=>$visit['id'],'stage'=>$submit?'submitted':'onsite'];
        });
    }

    public function latest(int $company,int $ticket): array
    {
        return $this->db->row('SELECT * FROM field_visits WHERE company_id=? AND ticket_id=? ORDER BY visit_no DESC LIMIT 1 FOR UPDATE',[$company,$ticket])
            ?? throw new BusinessError('暂无派工。',404);
    }

    private function stage(int $company,int $ticket,string $stage): void
    {
        $this->db->run('UPDATE asset_service_cases SET stage=? WHERE company_id=? AND ticket_id=?',[$stage,$company,$ticket]);
    }
}
