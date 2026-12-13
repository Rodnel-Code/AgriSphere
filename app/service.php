<?php
declare(strict_types=1);
function ticketState(int $id,string $state,array $extra=[]): void {
    change('tickets',$id,['state'=>$state]+$extra);
    add('ticket_history',['ticket_id'=>$id,'state'=>$state,'changed_by'=>uid()]);
}
function eligible(int $ticket,int $tech,int $vehicle,string $start,string $end,int $except=0): bool {
    global $zone;
    $local=new DateTimeZone($zone);
    $date=(new DateTimeImmutable($start))->setTimezone($local)->format('Y-m-d');
    $last=(new DateTimeImmutable($end))->setTimezone($local)->format('Y-m-d');
    $techFilter=['technician_id'=>$tech];
    $k=one('technicians',['id'=>$tech,'active'=>1]);
    if(!$k||!one('employees',['id'=>$k['employee_id'],'active'=>1,'branch_id'=>branch()])) return false;
    if(!one('assets',['id'=>$vehicle,'asset_type'=>'vehicle','active'=>1,'branch_id'=>branch(),'next_due_on'=>['$gte'=>max(today(),$last)]])) return false;
    if(!one('technician_shifts',$techFilter+['branch_id'=>branch(),'starts_at'=>['$lte'=>$start],'ends_at'=>['$gte'=>$end]])) return false;
    if(one('attendance',$techFilter+['work_date'=>$date,'status'=>'absent'])) return false;
    $overlap=['starts_at'=>['$lt'=>$end],'ends_at'=>['$gt'=>$start]];
    if(one('leave_periods',$techFilter+$overlap+['state'=>'approved'])) return false;
    if(one('visits',$overlap+['id'=>['$ne'=>$except],'state'=>['$in'=>['assigned','started']],'$or'=>[$techFilter,['vehicle_id'=>$vehicle]]])) return false;
    foreach(many('ticket_skills',['ticket_id'=>$ticket]) as $skill)
        if(!one('technician_skills',$techFilter+['skill_id'=>$skill['skill_id'],'valid_from'=>['$lte'=>$date],
            '$or'=>[['valid_until'=>null],['valid_until'=>['$gte'=>$last]]]])) return false;
    return true;
}
function suggest(int $id): array {
    permit('manage');
    $ticket=must('tickets',['id'=>$id,'branch_id'=>branch(),'state'=>'ready']);
    check($ticket['estimated_minutes'],'Set job duration first');
    $cars=many('assets',['branch_id'=>branch(),'active'=>1,'asset_type'=>'vehicle','next_due_on'=>['$gte'=>today()]],['sort'=>['id'=>1]]);
    $shifts=many('technician_shifts',['branch_id'=>branch(),'ends_at'=>['$gt'=>now()],'starts_at'=>['$lt'=>gmdate('Y-m-d H:i:s',time()+14*86400)]],['sort'=>['starts_at'=>1]]);
    $best=null; $limit=0;
    foreach($shifts as $shift){
        $from=max(strtotime($shift['starts_at']),(int)(ceil((time()+60)/900)*900));
        $until=min(time()+14*86400,strtotime($shift['ends_at']))-$ticket['estimated_minutes']*60;
        for($ts=$from;$ts<=$until;$ts+=900){
            $start=gmdate('Y-m-d H:i:s',$ts);
            if($best&&$start>=$best['starts_at']) break;
            $end=gmdate('Y-m-d H:i:s',$ts+$ticket['estimated_minutes']*60);
            foreach($cars as $car){
                check(++$limit<=3000,'Narrow shift availability before searching',409);
                if(eligible($id,$shift['technician_id'],$car['id'],$start,$end)){
                    $best=['technician_id'=>$shift['technician_id'],'vehicle_id'=>$car['id'],'starts_at'=>$start,'ends_at'=>$end];
                    break 2;
                }
            }
        }
    }
    return ['suggestion'=>$best];
}
function serviceAction(string $action,int $id): array {
    global $input,$user;
    $u=uid(); $b=branch();
    switch($action){
    case 'ticket':
        permit('service');
        $d=fields('customer_id:id serial_no problem:long');
        must('customers',['id'=>$d['customer_id'],'active'=>1]);
        $sale=one('sold_units',['serial_no'=>$d['serial_no']],['collation'=>['locale'=>'en','strength'=>2]]);
        if($sale){
            $sale=saleInfo($sale);
            if($sale['customer_id']!==$d['customer_id']||$sale['branch_id']!==$b) $sale=null;
        }
        if(isset($input['sales_line_id'])) check($sale&&$sale['sales_line_id']===val('sales_line_id','id'),'Sale mismatch');
        $valid=$sale&&$sale['warranty_until']>=today();
        $serviceType=val('service_type','short',true) ?: ($valid?'Warranty Repair':'Out-of-Warranty Repair');
        $urgent=!empty($input['urgent'])?1:0;
        $model=$sale['equipment_model']??val('equipment_model','short',true);
        $category=$sale['equipment_category']??val('equipment_category','short',true);
        $state=$valid?'ready':'pending';
        $id=add('tickets',$d+[
            'code'=>codeFor('REP'),'branch_id'=>$b,'opened_by'=>$u,'unit_id'=>$sale['id']??null,
            'sales_line_id'=>$sale['sales_line_id']??null,'service_type'=>$serviceType,'urgent'=>$urgent,
            'equipment_model'=>$model,'equipment_category'=>$category,
            'warranty_result'=>$sale?($valid?'valid':'expired'):'unverified',
            'coverage'=>$valid?'warranty':'pending','state'=>$state
        ]);
        ticketState($id,$state);
        alert('manage','Service ticket',$state,'SCR-05',$id);
        break;
    case 'warranty':
        permit('manage');
        $t=must('tickets',['id'=>$id,'branch_id'=>$b]);
        inState($t,'pending');
        $d=fields('decision:short reason:long?');
        check(in_array($d['decision'],['approve','reject'],true));
        add('warranty_decisions',$d+['ticket_id'=>$id,'manager_id'=>$u]);
        ticketState($id,'ready',['coverage'=>$d['decision']==='approve'?'warranty':'non_warranty']);
        break;
    case 'requirements':
    case 'assign':
        permit('manage');
        $t=must('tickets',['id'=>$id,'branch_id'=>$b]);
        inState($t,'ready');
        if($action==='requirements'){
            $duration=val('estimated_minutes','id');
            $skills=$input['skill_ids']??[];
            check($duration<=1440&&is_array($skills)&&array_is_list($skills)&&count($skills)<=50);
            change('tickets',$id,['estimated_minutes'=>$duration]);
            removeDocs('ticket_skills',['ticket_id'=>$id]);
            foreach($skills as $skill){
                check(is_int($skill)&&$skill>0);
                add('ticket_skills',['ticket_id'=>$id,'skill_id'=>$skill]);
            }
            break;
        }
        $d=fields('technician_id:id vehicle_id:id starts_at:time');
        check($t['estimated_minutes']&&$d['starts_at']>=now(),'Set duration and future start');
        $d['ends_at']=gmdate('Y-m-d H:i:s',strtotime($d['starts_at'])+$t['estimated_minutes']*60);
        must('technicians',$d['technician_id']);
        must('assets',['id'=>$d['vehicle_id'],'branch_id'=>$b]);
        check(eligible($id,$d['technician_id'],$d['vehicle_id'],$d['starts_at'],$d['ends_at']),'Schedule, skills or vehicle conflict',409);
        $visit=add('visits',$d+['ticket_id'=>$id,'state'=>'assigned','assigned_by'=>$u,'code'=>codeFor('VIS')]);
        ticketState($id,'assigned');
        return ['id'=>$visit];
    case 'unassign':
    case 'start_visit':
    case 'report':
        permit($action==='unassign'?'manage':'field');
        $v=must('visits',$id);
        must('tickets',['id'=>$v['ticket_id'],'branch_id'=>$b]);
        $v['employee_id']=must('technicians',$v['technician_id'])['employee_id'];
        inState($v,$action==='report'?'started':'assigned');
        if($action==='unassign'){
            change('visits',$id,['state'=>'cancelled']);
            ticketState($v['ticket_id'],'ready');
            break;
        }
        check($v['employee_id']===$user['employee_id'],'Not assigned to this technician',403);
        if($action==='start_visit'){
            check(eligible($v['ticket_id'],$v['technician_id'],$v['vehicle_id'],$v['starts_at'],$v['ends_at'],$id),'Assignment blocked',409);
            change('visits',$id,['state'=>'started','dispatched_at'=>now()]);
            ticketState($v['ticket_id'],'in_repair');
        } else {
            add('service_reports',fields('parts_used:long? work_result:long')+['visit_id'=>$id,'submitted_by'=>$u]);
            change('visits',$id,['state'=>'completed']);
            ticketState($v['ticket_id'],'completed',['completed_at'=>now()]);
            alert('service','Report submitted','Awaiting closure','SCR-05',$v['ticket_id']);
        }
        break;
    case 'close_ticket':
        permit('service');
        inState(must('tickets',['id'=>$id,'branch_id'=>$b]),'completed');
        ticketState($id,'closed',['closed_by'=>$u,'closed_at'=>now()]);
        break;
    case 'dispatch_service':
        permit('service manage');
        $t=must('tickets',['id'=>$id,'branch_id'=>$b]);
        $status=val('status','short');
        check(in_array($status,['pending','ready','assigned','in_repair','awaiting_parts','completed'],true),'Invalid status');
        $techId=val('technician_id','id',true);
        $date=val('scheduled_date','date',true);
        $msu=val('msu_unit','short',true);
        $partId=val('part_product_id','id',true);
        $partQty=$partId?(val('part_qty','qty',true) ?? '1'):null;
        $notes=val('resolution_notes','long',true);
        if($status==='completed') check($notes!==null && trim($notes)!=='','Resolution / diagnostic notes are required to complete service');
        if($techId){
            must('technicians',['id'=>$techId,'active'=>1]);
            if($date){
                foreach(many('leave_periods',['technician_id'=>$techId,'state'=>'approved']) as $lv){
                    if(substr($lv['starts_at'],0,10)<=$date && substr($lv['ends_at'],0,10)>=$date){
                        audit('TECH_CONFLICT_PREVENTED',$id,'denied');
                        throw new ApiError('Conflict: Technician is on approved HR leave on '.$date,409);
                    }
                }
                foreach(many('visits',['technician_id'=>$techId,'state'=>['$in'=>['assigned','started']],'ticket_id'=>['$ne'=>$id]]) as $vis){
                    $vDate=$vis['scheduled_date']??substr($vis['starts_at'],0,10);
                    if($vDate===$date){
                        $visTicket=one('tickets',['id'=>$vis['ticket_id']]);
                        $visBranch=$visTicket?must('branches',$visTicket['branch_id'])['name']:'another branch';
                        audit('TECH_CONFLICT_PREVENTED',$id,'denied');
                        throw new ApiError('Conflict: Technician is already assigned to '.$visBranch.' on '.$date,409);
                    }
                }
            }
            $visitDate=$date?:today();
            $existingVisit=one('visits',['ticket_id'=>$id,'state'=>['$in'=>['assigned','started']]],['sort'=>['id'=>-1]]);
            $visitState=$status==='completed'?'completed':($status==='in_repair'?'started':'assigned');
            if($existingVisit){
                change('visits',$existingVisit['id'],[
                    'technician_id'=>$techId,'msu_unit'=>$msu,'scheduled_date'=>$visitDate,
                    'starts_at'=>$visitDate.' 08:00:00','ends_at'=>$visitDate.' 12:00:00','state'=>$visitState
                ]);
            } else {
                add('visits',[
                    'code'=>codeFor('VIS'),'ticket_id'=>$id,'technician_id'=>$techId,'vehicle_id'=>null,
                    'msu_unit'=>$msu,'scheduled_date'=>$visitDate,'starts_at'=>$visitDate.' 08:00:00',
                    'ends_at'=>$visitDate.' 12:00:00','state'=>$visitState,'assigned_by'=>$u
                ]);
            }
        }
        $partsSummary=$t['parts_used']??null;
        if($partId){
            $partProduct=must('products',$partId);
            $rows=stockRows($b,$partId);
            $avail='0';
            foreach($rows as $r) $avail=bcadd($avail,(string)$r['available'],3);
            if($status==='completed'){
                check(bccomp($avail,(string)$partQty,3)>=0,'Insufficient branch stock for '.$partProduct['name'],409);
                $need=(string)$partQty;
                foreach($rows as $r){
                    if(bccomp($need,'0',3)<=0) break;
                    $take=bccomp((string)$r['available'],$need,3)>=0?$need:(string)$r['available'];
                    if(bccomp($take,'0',3)<=0) continue;
                    $bal=must('stock_balances',$r['id']);
                    change('stock_balances',$r['id'],['on_hand'=>bcsub((string)$bal['on_hand'],$take,3)]);
                    add('stock_movements',['balance_id'=>$r['id'],'event_type'=>'service_out','qty'=>$take,'direction'=>'out','actor_id'=>$u,'event_key'=>'SRV-'.$id.'-'.$r['id'].'-'.bin2hex(random_bytes(4))]);
                    $need=bcsub($need,$take,3);
                }
            }
            $partsSummary=$partProduct['name'].' x'.$partQty;
        }
        $extra=[
            'assigned_technician_id'=>$techId??($t['assigned_technician_id']??null),
            'msu_unit'=>$msu??($t['msu_unit']??null),
            'scheduled_date'=>$date??($t['scheduled_date']??null),
            'resolution_notes'=>$notes??($t['resolution_notes']??null),
            'parts_used'=>$partsSummary,
        ];
        if($status==='completed') $extra['completed_at']=now();
        ticketState($id,$status,$extra);
        if($status==='completed' && !empty($t['unit_id'])){
            $unit=one('sold_units',['id'=>$t['unit_id']]);
            if($unit){
                $log=$unit['maintenance_logbook']??[];
                if(!is_array($log)) $log=[];
                $log[]=[
                    'date'=>today(),'ticket_code'=>$t['code'],'service_type'=>$t['service_type']??'Repair',
                    'notes'=>$notes,'msu_unit'=>$msu,'parts'=>$partsSummary
                ];
                $nextDue=gmdate('Y-m-d',strtotime(today().' +90 days'));
                change('sold_units',$unit['id'],[
                    'lastMaintenanceDate'=>today(),'nextMaintenanceDue'=>$nextDue,'maintenance_logbook'=>$log
                ]);
            }
        }
        break;
    case 'seed_repairs':
        permit('service manage');
        ensureRepairSeeded($u);
        break;
    case 'complaint':
        permit('service');
        $d=fields('ticket_id:id? customer_id:id batch_id:id issue:long');
        if($d['ticket_id']) must('tickets',['id'=>$d['ticket_id'],'customer_id'=>$d['customer_id'],'branch_id'=>$b]);
        check(stockRows($b,null,$d['batch_id']),'Batch unavailable',404);
        $id=add('complaints',$d+['branch_id'=>$b,'opened_by'=>$u,'state'=>'open','code'=>codeFor('CMP')]);
        break;
    case 'nonconformance':
    case 'close_complaint':
        permit('inspect service');
        inState(must('complaints',['id'=>$id,'branch_id'=>$b]),'open');
        if($action==='nonconformance') $id=add('nonconformances',['code'=>codeFor('NC'),'complaint_id'=>$id,'details'=>val('details','long'),'state'=>'open','created_by'=>$u]);
        else change('complaints',$id,['state'=>'closed','closed_by'=>$u,'closed_at'=>now()]);
        break;
    case 'resolve':
        permit('inspect');
        readResource('nonconformances',$id);
        inState(must('nonconformances',$id),'open');
        change('nonconformances',$id,['state'=>'resolved','resolved_at'=>now()]);
        break;
    case 'open_work':
        permit('maintain');
        $a=must('assets',['id'=>$id,'branch_id'=>$b,'active'=>1]);
        $id=add('work_orders',['code'=>codeFor('WO'),'asset_id'=>$id,'due_on'=>$a['next_due_on'],'state'=>'open']);
        break;
    case 'close_work':
        permit('maintain');
        $wo=must('work_orders',['id'=>$id,'state'=>'open']);
        $a=must('assets',['id'=>$wo['asset_id'],'branch_id'=>$b]);
        $d=fields('work_performed:long completed_on:date');
        check($d['completed_on']<=today()&&$d['completed_on']>=$a['last_service_on'],'Invalid completion date');
        change('work_orders',$id,$d+['state'=>'closed','closed_by'=>$u,'closed_at'=>now()]);
        $next=gmdate('Y-m-d',strtotime($d['completed_on'].' +'.$a['interval_days'].' days'));
        change('assets',$a['id'],['last_service_on'=>$d['completed_on'],'next_due_on'=>$next]);
        break;
    default: throw new ApiError('Unknown action',404);
    }
    return ['id'=>$id];
}
function ensureRepairSeeded(int $u): void {
    if(one('tickets')) return;
    $negros=[
        ['code'=>'BCD','name'=>'Bacolod Main','timezone_name'=>'Asia/Manila'],
        ['code'=>'SGY','name'=>'Sagay Northern','timezone_name'=>'Asia/Manila'],
        ['code'=>'KBK','name'=>'Kabankalan Southern','timezone_name'=>'Asia/Manila'],
        ['code'=>'BGO','name'=>'Bago Central','timezone_name'=>'Asia/Manila'],
    ];
    $branchIds=[];
    foreach($negros as $nb){
        $existing=one('branches',['code'=>$nb['code']]);
        $branchIds[]=$existing?$existing['id']:add('branches',$nb+['active'=>1]);
    }
    $customerSpecs=[
        ['NEG-FRM-01','Mang Kanor Rice Farm'],
        ['NEG-FRM-02','Silay Smallholders Farm'],
        ['NEG-COP-01','Negros Occidental Cane Cooperative'],
        ['NEG-COP-02','Sagay Farmers Multi-Purpose Coop'],
        ['NEG-COM-01','Hacienda San Isidro Commercial Farm'],
        ['NEG-COM-02','Kabankalan Agro-Industrial Estate'],
        ['NEG-RET-01','Panay-Negros Agri Supply Retail'],
        ['NEG-RET-02','La Carlota Rural Hardware & Agri'],
        ['NEG-LGU-01','Municipality of Murcia Agriculture Office'],
        ['NEG-LGU-02','City of Bago LGU Agri-Extension'],
    ];
    $customerIds=[];
    foreach($customerSpecs as [$code,$name]){
        $c=one('customers',['code'=>$code]);
        $customerIds[]=$c?$c['id']:add('customers',['code'=>$code,'name'=>$name,'email'=>strtolower($code).'@example.test','active'=>1]);
    }
    $techIds=array_column(many('technicians',['active'=>1]),'id');
    $techNames=['Mateo Reyes','Clara Mendoza','Rafael Villanueva','Elena Torres','Diego Castro','Sofia Navarro','Andres Ramos','Lucia Bautista','Gabriel Salazar','Isabel Aquino','Tomas Morales','Carmen Cruz','Marco Diaz','Teresa Lim','Lucas Tan'];
    for($i=count($techIds);$i<15;$i++){
        $empNo=sprintf('EMP-NEG-%03d',$i+1);
        $emp=one('employees',['employee_no'=>$empNo]);
        $empId=$emp?$emp['id']:add('employees',['employee_no'=>$empNo,'full_name'=>$techNames[$i],'branch_id'=>$branchIds[$i%4],'active'=>1]);
        $techIds[]=add('technicians',['employee_id'=>$empId,'active'=>1]);
    }
    $today=today();
    $day1=gmdate('Y-m-d',strtotime($today.' +1 days'));
    $day2=gmdate('Y-m-d',strtotime($today.' +2 days'));
    for($i=0;$i<15;$i++){
        $tid=$techIds[$i];
        if(!one('leave_periods',['technician_id'=>$tid,'state'=>'approved'])){
            add('leave_periods',['technician_id'=>$tid,'starts_at'=>$day1.' 00:00:00','ends_at'=>$day2.' 23:59:59','state'=>'approved','recorded_by'=>$u]);
        }
    }
    $models=['Kubota L4018 Tractor','Yanmar YH850 Combine Harvester','Solar Drip Irrigation Kit 500m','Massey Ferguson MF240','Honda GX390 Rice Thresher'];
    $cats=['Tractor','Harvester','Irrigation','Tractor','Thresher'];
    $issues=[
        'Hydraulic PTO pressure drop during cane furrow plowing',
        'Thresher drum belt slip and bearing vibration',
        'Solar pump controller fault and pressure loss',
        'Scheduled 250-hour engine oil & fuel filter service',
        'Recoil starter assembly jammed during harvest prep',
    ];
    $unresolvedStates=['pending','ready','assigned','in_repair','awaiting_parts'];
    $ticketIds=[];
    for($i=1;$i<=124;$i++){
        $unresolved=$i<=47;
        $state=$unresolved?$unresolvedStates[($i-1)%count($unresolvedStates)]:'completed';
        $mIdx=($i-1)%count($models);
        $techId=$techIds[($i-1)%count($techIds)];
        $warranty=$i%5===0?'unverified':($i%2===0?'expired':'valid');
        $coverage=$warranty==='valid'?'warranty':($warranty==='expired'?'non_warranty':'pending');
        $tid=add('tickets',[
            'code'=>codeFor('REP'),
            'branch_id'=>$branchIds[($i-1)%4],
            'customer_id'=>$customerIds[($i-1)%count($customerIds)],
            'serial_no'=>sprintf('NEG-%s-%04d',strtoupper(substr($cats[$mIdx],0,3)),$i),
            'equipment_model'=>$models[$mIdx],
            'equipment_category'=>$cats[$mIdx],
            'service_type'=>$i%3===0?'Preventive Maintenance':($warranty==='valid'?'Warranty Repair':'Out-of-Warranty Repair'),
            'urgent'=>$i<=20?1:0,
            'problem'=>$issues[$mIdx],
            'warranty_result'=>$warranty,
            'coverage'=>$coverage,
            'assigned_technician_id'=>$techId,
            'msu_unit'=>sprintf('MSU-%02d',1+(($i-1)%6)),
            'scheduled_date'=>$unresolved?$day1:$today,
            'state'=>$state,
            'opened_by'=>$u,
            'completed_at'=>$state==='completed'?now():null,
        ]);
        $ticketIds[]=$tid;
    }
    for($i=1;$i<=21;$i++){
        $techId=$techIds[($i-1)%count($techIds)];
        $cDate=$i%2===0?$day2:$day1;
        add('visits',[
            'code'=>codeFor('VIS'),
            'ticket_id'=>$ticketIds[$i-1],
            'technician_id'=>$techId,
            'vehicle_id'=>null,
            'msu_unit'=>sprintf('MSU-%02d',1+(($i-1)%6)),
            'scheduled_date'=>$cDate,
            'starts_at'=>$cDate.' 08:00:00',
            'ends_at'=>$cDate.' 12:00:00',
            'state'=>'assigned',
            'assigned_by'=>$u,
            'conflict_flagged'=>1,
            'conflict_reason'=>'Overlaps approved HR leave on '.$cDate,
        ]);
    }
    audit('SEED_REPAIRS',124);
}
