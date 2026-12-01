<?php

declare(strict_types=1);

namespace CustomerSuite;

final class FieldReview
{
    public function __construct(private readonly Database $db)
    {
    }

    public function report(Access $actor, int $company, int $agreement, int $days = 7): array
    {
        return $this->db->transaction(function () use ($actor,$company,$agreement,$days): array {
            (new SuccessContracts($this->db))->lock($actor,$company,$agreement,false);
            $days=Input::integer($days,'观察天数',1,90);
            $asOf=$this->db->row('SELECT UTC_TIMESTAMP(6) AS at_time')['at_time'];
            $rows=$this->db->rows("SELECT c.ticket_id,a.serial_no,v.submitted_at,DATE_ADD(v.submitted_at, INTERVAL ? DAY) AS observation_end,
                    r.visit_no,r.revisit_reason,r.start_at AS revisit_at
                FROM asset_service_cases c JOIN service_assets a ON a.company_id=c.company_id AND a.id=c.asset_id
                JOIN field_visits v ON v.company_id=c.company_id AND v.ticket_id=c.ticket_id AND v.visit_no=1
                LEFT JOIN field_visits r ON r.company_id=v.company_id AND r.ticket_id=v.ticket_id AND r.visit_no>1 AND r.checked_in_at IS NOT NULL
                    AND r.checked_in_at BETWEEN v.submitted_at AND DATE_ADD(v.submitted_at, INTERVAL ? DAY)
                WHERE c.company_id=? AND c.agreement_id=? AND c.stage<>'void' AND DATE_ADD(v.submitted_at, INTERVAL ? DAY)<=?
                ORDER BY c.ticket_id,r.visit_no",[$days,$days,$company,$agreement,$days,$asOf]);
            $tickets=[];
            foreach ($rows as $row) {
                $id=$row['ticket_id'];
                $tickets[$id]??=['ticket_id'=>$id,'serial_no'=>$row['serial_no'],'submitted_at'=>$row['submitted_at'],
                    'observation_end'=>$row['observation_end'],'revisits'=>[]];
                if ($row['visit_no']!==null) {
                    $tickets[$id]['revisits'][]=['visit_no'=>$row['visit_no'],'reason'=>$row['revisit_reason'],'start_at'=>$row['revisit_at']];
                }
            }
            $firstFix=count(array_filter($tickets,static fn(array $ticket):bool=>$ticket['revisits']===[]));
            $overdue=$this->db->rows('SELECT e.ticket_id,e.clock_kind,e.missed_deadline,e.supervisor_id FROM service_escalations e
                JOIN asset_service_cases c ON c.company_id=e.company_id AND c.ticket_id=e.ticket_id WHERE c.company_id=? AND c.agreement_id=?
                ORDER BY e.ticket_id',[$company,$agreement]);
            $credits=$this->db->rows('SELECT currency,SUM(discount_minor) AS discount_minor,SUM(amount_minor) AS payable_minor FROM field_charges
                WHERE company_id=? AND agreement_id=? GROUP BY currency ORDER BY currency',[$company,$agreement]);
            return ['agreement_id'=>$agreement,'as_of_utc'=>$asOf,'observation_days'=>$days,'completed'=>count($tickets),'first_fix_count'=>$firstFix,
                'first_fix_percent'=>$tickets?round(100*$firstFix/count($tickets),2):null,'tickets'=>array_values($tickets),'overdue'=>$overdue,'amounts'=>$credits];
        });
    }

    public function attach(Access $actor,int $company,array $data):array
    {
        return $this->db->transaction(function () use ($actor,$company,$data):array {
            $review=$this->report($actor,$company,$data['agreement_id'],$data['days']);
            $renewal=$this->db->row('SELECT id,owner_id,state FROM renewals WHERE company_id=? AND agreement_id=? AND id=? FOR UPDATE',
                [$company,$data['agreement_id'],$data['renewal_id']]);
            if (!$renewal || (!$actor->has($company,'manager') && $renewal['owner_id']!==$actor->userId)) {throw new BusinessError('未找到有权办理的续约案件。',404);}
            if (!in_array($renewal['state'],['scheduled','working'],true)) {throw new BusinessError('续约案件已结束。',409);}
            $this->db->run('INSERT INTO field_renewal_reviews(company_id,renewal_id,snapshot,attached_by) VALUES(?,?,?,?) AS incoming
                ON DUPLICATE KEY UPDATE snapshot=incoming.snapshot,attached_by=incoming.attached_by,attached_at=UTC_TIMESTAMP(6)',
                [$company,$renewal['id'],Input::json($review),$actor->userId]);
            return ['agreement_id'=>$data['agreement_id'],'renewal_id'=>$renewal['id'],'as_of_utc'=>$review['as_of_utc']];
        });
    }
}
