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
        check(getenv('AIES_SAMPLE_DATA')!=='0','Sample data is disabled',403);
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
    ensureCaseStudySeeded($u);
}
function ensureCaseStudySeeded(int $u): void {
    if(one('audit_events',['action_code'=>'SAMPLE_DATA_SEEDED'],['projection'=>['id'=>1]])) return;
    $today=today();
    $relDate=static fn(int $d): string => gmdate('Y-m-d',strtotime($today." {$d} days"));
    $relTime=static fn(int $d,string $t='08:00:00'): string => $relDate($d).' '.$t;

    $negros=[
        ['code'=>'BCD','name'=>'Bacolod Main','timezone_name'=>'Asia/Manila'],
        ['code'=>'SGY','name'=>'Sagay Northern','timezone_name'=>'Asia/Manila'],
        ['code'=>'KBK','name'=>'Kabankalan Southern','timezone_name'=>'Asia/Manila'],
        ['code'=>'BGO','name'=>'Bago Central','timezone_name'=>'Asia/Manila'],
    ];
    $branchSpecs=array_merge($negros,[
        ['code'=>'CW-N','name'=>'Negros North Central Warehouse','timezone_name'=>'Asia/Manila'],
        ['code'=>'CW-S','name'=>'Negros South Central Warehouse','timezone_name'=>'Asia/Manila'],
    ]);
    $branchRows=many('branches',['code'=>['$in'=>array_column($branchSpecs,'code')]]);
    $branchByCode=array_column($branchRows,null,'code');$branchInsert=[];
    foreach($branchSpecs as $spec) if(!isset($branchByCode[$spec['code']])) $branchInsert[]=$spec+['active'=>1];
    $newBranchIds=addMany('branches',$branchInsert);
    foreach($branchInsert as $i=>$row) $branchByCode[$row['code']]=['id'=>$newBranchIds[$i]];
    $branchIds=array_map(fn($b)=>$branchByCode[$b['code']]['id'],$negros);
    $warehouses=array_map(fn($b)=>$branchByCode[$b['code']]['id'],array_slice($branchSpecs,4));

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
    $existingCustomers=many('customers',['code'=>['$in'=>array_column($customerSpecs,0)]]);
    $customerByCode=array_column($existingCustomers,null,'code');$newCustomers=[];
    foreach($customerSpecs as [$code,$name]) if(!isset($customerByCode[$code])) $newCustomers[]=['code'=>$code,'name'=>$name,'email'=>strtolower($code).'@example.test','active'=>1];
    $newCustomerIds=addMany('customers',$newCustomers);
    foreach($newCustomers as $i=>$row) $customerByCode[$row['code']]=['id'=>$newCustomerIds[$i]];
    $customerIds=array_map(fn($c)=>$customerByCode[$c[0]]['id'],$customerSpecs);

    $supplierSpecs=[
        ['SUP-NEG-01','Visayas Agro-Machinery Corp.'],
        ['SUP-NEG-02','Negros Crop Nutrition Supply'],
        ['SUP-NEG-03','Philippine Hybrid Seeds Co.'],
    ];
    $existingSuppliers=many('suppliers',['code'=>['$in'=>array_column($supplierSpecs,0)]]);
    $supplierByCode=array_column($existingSuppliers,null,'code');$newSuppliers=[];
    foreach($supplierSpecs as [$code,$name]) if(!isset($supplierByCode[$code])) $newSuppliers[]=['code'=>$code,'name'=>$name,'email'=>strtolower($code).'@example.test','active'=>1];
    $newSupplierIds=addMany('suppliers',$newSuppliers);
    foreach($newSuppliers as $i=>$row) $supplierByCode[$row['code']]=['id'=>$newSupplierIds[$i]];
    $supplierIds=array_map(fn($s)=>$supplierByCode[$s[0]]['id'],$supplierSpecs);

    $productSpecs=[
        ['MCH-KUB-4018','Kubota L4018 Tractor','machinery','unit',0,1,24],
        ['MCH-YAN-850','Yanmar YH850 Combine Harvester','machinery','unit',0,1,24],
        ['IRR-DRP-500','Solar Drip Irrigation Kit 500m','irrigation','set',0,1,12],
        ['FRT-UREA-50','Granular Urea 46-0-0 (50kg)','fertilizer','bag',1,0,0],
        ['FRT-NPK-14','Complete Fertilizer 14-14-14 (50kg)','fertilizer','bag',1,0,0],
        ['SED-RICE-20','Hybrid Rice Seed NSIC Rc222 (20kg)','seeds','sack',1,0,0],
        ['SED-CORN-18','Yellow Hybrid Corn Seed (18kg)','seeds','sack',1,0,0],
        ['PRT-HYD-01','Hydraulic Filter Kit','parts','kit',0,0,6],
    ];
    $existingProducts=many('products',['sku'=>['$in'=>array_column($productSpecs,0)]]);
    $productBySku=array_column($existingProducts,null,'sku');$newProducts=[];
    foreach($productSpecs as [$sku,$name,$cat,$unit,$exp,$ser,$war]) if(!isset($productBySku[$sku])) $newProducts[]=['sku'=>$sku,'name'=>$name,'category'=>$cat,'unit'=>$unit,'expiry_tracked'=>$exp,'serialized'=>$ser,'warranty_months'=>$war,'active'=>1];
    $newProductIds=addMany('products',$newProducts);
    foreach($newProducts as $i=>$row) $productBySku[$row['sku']]=['id'=>$newProductIds[$i]];
    $productIds=array_map(fn($p)=>$productBySku[$p[0]]['id'],$productSpecs);

    $techNames=['Mateo Reyes','Clara Mendoza','Rafael Villanueva','Elena Torres','Diego Castro','Sofia Navarro','Andres Ramos','Lucia Bautista','Gabriel Salazar','Isabel Aquino','Tomas Morales','Carmen Cruz','Marco Diaz','Teresa Lim','Lucas Tan'];
    $empNos=array_map(fn($i)=>sprintf('EMP-NEG-%03d',$i+1),range(0,14));
    $employeeByNo=array_column(many('employees',['employee_no'=>['$in'=>$empNos]]),null,'employee_no');
    $employeeRows=[];
    foreach($empNos as $i=>$empNo) if(!isset($employeeByNo[$empNo])) $employeeRows[]=['employee_no'=>$empNo,'full_name'=>$techNames[$i],'branch_id'=>$branchIds[$i%4],'active'=>1];
    $newEmployeeIds=addMany('employees',$employeeRows);
    foreach($employeeRows as $i=>$row) $employeeByNo[$row['employee_no']]=['id'=>$newEmployeeIds[$i]];
    $employeeIds=array_map(fn($no)=>$employeeByNo[$no]['id'],$empNos);
    $technicianRows=many('technicians',['employee_id'=>['$in'=>$employeeIds]]);
    $techByEmployee=array_column($technicianRows,null,'employee_id');$newTechnicians=[];$newTechEmployees=[];
    foreach($employeeIds as $employeeId){
        if(isset($techByEmployee[$employeeId])){
            if(!$techByEmployee[$employeeId]['active']) change('technicians',$techByEmployee[$employeeId]['id'],['active'=>1]);
        } else {$newTechnicians[]=['employee_id'=>$employeeId,'active'=>1];$newTechEmployees[]=$employeeId;}
    }
    $newTechIds=addMany('technicians',$newTechnicians);
    foreach($newTechEmployees as $i=>$employeeId) $techByEmployee[$employeeId]=['id'=>$newTechIds[$i]];
    $techIds=array_map(fn($employeeId)=>$techByEmployee[$employeeId]['id'],$employeeIds);

    $day1=$relDate(1); $day2=$relDate(2);
    $leaveRows=[];
    for($i=0;$i<15;$i++){
        $tid=$techIds[$i];
        if(!one('leave_periods',['technician_id'=>$tid,'state'=>'approved'])){
            $leaveRows[]=['technician_id'=>$tid,'starts_at'=>$day1.' 00:00:00','ends_at'=>$day2.' 23:59:59','state'=>'approved','recorded_by'=>$u];
        }
    }
    addMany('leave_periods',$leaveRows);

    // 7. Asset Maintenance: 18 overdue activities
    if(!one('assets',['next_due_on'=>['$lt'=>$today],'active'=>1])){
        for($i=1;$i<=6;$i++){
            if(!one('assets',['code'=>sprintf('MSU-%02d',$i)])){
                add('assets',['code'=>sprintf('MSU-%02d',$i),'name'=>sprintf('Mobile Service Unit %02d',$i),'branch_id'=>$branchIds[($i-1)%4],'asset_type'=>'vehicle','interval_days'=>90,'last_service_on'=>$relDate(-45),'next_due_on'=>$relDate(45),'active'=>1]);
            }
        }
        $assetRows=[]; $assetDues=[];
        for($i=1;$i<=18;$i++){
            $code=sprintf('EQP-OVR-%02d',$i);
            if(one('assets',['code'=>$code])) continue;
            $due=$relDate(-($i+1));
            $assetRows[]=['code'=>$code,'name'=>sprintf('Branch Service Equipment %02d',$i),'branch_id'=>$branchIds[($i-1)%4],'asset_type'=>'equipment','interval_days'=>90,'last_service_on'=>$relDate(-110),'next_due_on'=>$due,'active'=>1];
            $assetDues[]=$due;
        }
        $createdAssetIds=addMany('assets',$assetRows);
        $woRows=[];
        foreach($createdAssetIds as $idx=>$aid){
            $woRows[]=['code'=>sprintf('WO-SMP-%03d',$idx+1),'asset_id'=>$aid,'due_on'=>$assetDues[$idx],'state'=>'open'];
        }
        addMany('work_orders',$woRows);
    }

    // 6. Batch & Expiry: 29 batches nearing expiration + stock for transfers
    $batchIds=array_column(many('batches'),'id');
    if(!$batchIds){
        $po=one('purchase_orders',['code'=>'PO-SMP-001']);
        $poId=$po?$po['id']:add('purchase_orders',['code'=>'PO-SMP-001','supplier_id'=>$supplierIds[1],'branch_id'=>$warehouses[0],'expected_on'=>$relDate(-5),'state'=>'received','created_by'=>$u]);
        $pl=one('purchase_lines',['po_id'=>$poId]);
        $poLineId=$pl?$pl['id']:add('purchase_lines',['po_id'=>$poId,'product_id'=>$productIds[3],'qty'=>'5000.000']);
        $batchRows=[]; $receiptMeta=[];
        for($i=1;$i<=29;$i++){
            $batchRows[]=['batch_no'=>sprintf('EXP-SMP-%03d',$i),'product_id'=>$productIds[3+($i%4)],'supplier_id'=>$supplierIds[1+($i%2)],'expiry_on'=>$relDate(3+($i%25))];
            $receiptMeta[]=$branchIds[($i-1)%4];
        }
        $batchIds=addMany('batches',$batchRows);
        $receiptRows=[];
        foreach($batchIds as $idx=>$bid){
            $receiptRows[]=['code'=>sprintf('RCV-SMP-%03d',$idx+1),'po_line_id'=>$poLineId,'batch_id'=>$bid,'branch_id'=>$receiptMeta[$idx],'qty'=>'25.000','received_by'=>$u,'quality_state'=>'approved'];
        }
        $receiptIds=addMany('receipts',$receiptRows);
        $balRows=[];
        foreach($receiptIds as $idx=>$rid){
            $balRows[]=['receipt_id'=>$rid,'branch_id'=>$receiptMeta[$idx],'on_hand'=>'25.000','reserved'=>'0.000'];
        }
        addMany('stock_balances',$balRows);
    }
    $opsBatch=one('batches',['batch_no'=>'OPS-SMP-001']);
    if(!$opsBatch){
        $po=one('purchase_orders',['code'=>'PO-SMP-001']);
        $poId=$po?$po['id']:add('purchase_orders',['code'=>'PO-SMP-001','supplier_id'=>$supplierIds[1],'branch_id'=>$warehouses[0],'expected_on'=>$relDate(-5),'state'=>'received','created_by'=>$u]);
        $pl=one('purchase_lines',['po_id'=>$poId,'product_id'=>$productIds[7]]);
        $poLineId=$pl?$pl['id']:add('purchase_lines',['po_id'=>$poId,'product_id'=>$productIds[7],'qty'=>'10000.000']);
        $batchId=add('batches',['batch_no'=>'OPS-SMP-001','product_id'=>$productIds[7],'supplier_id'=>$supplierIds[0],'expiry_on'=>null]);
        $receipts=[];
        foreach(array_merge($branchIds,$warehouses) as $idx=>$branchId)
            $receipts[]=['code'=>sprintf('RCV-OPS-%02d',$idx+1),'po_line_id'=>$poLineId,'batch_id'=>$batchId,'branch_id'=>$branchId,'qty'=>'1000.000','received_by'=>$u,'quality_state'=>'approved'];
        $receiptIds=addMany('receipts',$receipts);
        $balances=[];
        foreach($receiptIds as $idx=>$rid) $balances[]=['receipt_id'=>$rid,'branch_id'=>array_merge($branchIds,$warehouses)[$idx],'on_hand'=>'1000.000','reserved'=>'0.000'];
        addMany('stock_balances',$balances);
        $opsBatch=['id'=>$batchId,'product_id'=>$productIds[7]];
    }
    $opsBalances=[];
    foreach(array_merge($branchIds,$warehouses) as $branchId){
        $receipt=one('receipts',['batch_id'=>$opsBatch['id'],'branch_id'=>$branchId]);
        if($receipt) $opsBalances[$branchId]=one('stock_balances',['receipt_id'=>$receipt['id'],'branch_id'=>$branchId]);
    }
    if(!one('receipts',['code'=>'RCV-QH-SMP-001'])){
        $heldBatchIds=addMany('batches',array_map(fn($i)=>[
            'batch_no'=>sprintf('QH-SMP-%03d',$i),'product_id'=>$productIds[7],
            'supplier_id'=>$supplierIds[0],'expiry_on'=>null
        ],range(1,4)));
        $heldReceipts=[];
        foreach($heldBatchIds as $i=>$batchId) $heldReceipts[]=[
            'code'=>sprintf('RCV-QH-SMP-%03d',$i+1),'po_line_id'=>$poLineId??one('purchase_lines',['product_id'=>$productIds[7]])['id'],
            'batch_id'=>$batchId,'branch_id'=>$branchIds[$i%count($branchIds)],'qty'=>'1.000',
            'received_by'=>$u,'quality_state'=>'hold'
        ];
        $heldReceiptIds=addMany('receipts',$heldReceipts);$heldBalances=[];
        foreach($heldReceiptIds as $i=>$receiptId) $heldBalances[]=[
            'receipt_id'=>$receiptId,'branch_id'=>$branchIds[$i%count($branchIds)],'on_hand'=>'0.000','reserved'=>'0.000'
        ];
        addMany('stock_balances',$heldBalances);
    }
    if(!one('receipts',['code'=>'RCV-QH-SMP-001'])){
        $heldBatchIds=addMany('batches',array_map(fn($i)=>[
            'batch_no'=>sprintf('QH-SMP-%03d',$i),'product_id'=>$productIds[7],
            'supplier_id'=>$supplierIds[0],'expiry_on'=>null
        ],range(1,4)));
        $heldReceipts=[];
        foreach($heldBatchIds as $i=>$batchId) $heldReceipts[]=[
            'code'=>sprintf('RCV-QH-SMP-%03d',$i+1),'po_line_id'=>$poLineId??one('purchase_lines',['product_id'=>$productIds[7]])['id'],
            'batch_id'=>$batchId,'branch_id'=>$branchIds[$i%count($branchIds)],'qty'=>'1.000',
            'received_by'=>$u,'quality_state'=>'hold'
        ];
        $heldReceiptIds=addMany('receipts',$heldReceipts);$heldBalances=[];
        foreach($heldReceiptIds as $i=>$receiptId) $heldBalances[]=[
            'receipt_id'=>$receiptId,'branch_id'=>$branchIds[$i%count($branchIds)],'on_hand'=>'0.000','reserved'=>'0.000'
        ];
        addMany('stock_balances',$heldBalances);
    }

    // 1. Order & Inventory: 780 monthly orders (96 pending), 35 transfers awaiting confirmation
    if(!one('sales_orders')){
        $orderRows=[];
        for($i=1;$i<=780;$i++){
            $pending=$i<=96;
            $orderRows[]=[
                'code'=>sprintf('SO-SMP-%04d',$i),
                'customer_id'=>$customerIds[($i-1)%count($customerIds)],
                'branch_id'=>$branchIds[($i-1)%4],
                'delivery_note'=>$pending?'Pending fulfillment':'Delivered',
                'state'=>$pending?'reserved':'delivered',
                'created_by'=>$u,
                'created_at'=>$relTime(-($i%28),'10:00:00'),
            ];
        }
        $orderIds=addMany('sales_orders',$orderRows);
        $lineRows=[];
        foreach($orderIds as $oid) $lineRows[]=['order_id'=>$oid,'product_id'=>$productIds[7],'qty'=>'1.000'];
        $lineIds=addMany('sales_lines',$lineRows);
        $reservationRows=[];$reservedByBranch=[];
        foreach(array_slice($lineIds,0,96) as $idx=>$lineId){
            $branchId=$branchIds[$idx%count($branchIds)];
            $balance=$opsBalances[$branchId]??null;
            if(!$balance) continue;
            $reservationRows[]=['balance_id'=>$balance['id'],'sales_line_id'=>$lineId,'qty'=>'1.000','state'=>'active'];
            $reservedByBranch[$branchId]=bcadd($reservedByBranch[$branchId]??'0','1.000',3);
        }
        addMany('reservations',$reservationRows);
        foreach($reservedByBranch as $branchId=>$qty){
            $balance=$opsBalances[$branchId];
            change('stock_balances',$balance['id'],['reserved'=>bcadd((string)$balance['reserved'],$qty,3)]);
        }
    }
    if(!one('transfers') && $batchIds){
        $trfRows=[];
        for($i=1;$i<=35;$i++){
            $trfRows[]=[
                'code'=>sprintf('TRF-SMP-%03d',$i),
                'source_id'=>$warehouses[$i%2],
                'destination_id'=>$branchIds[($i-1)%4],
                'product_id'=>$productIds[7],
                'batch_id'=>$opsBatch['id'],
                'qty'=>'10.000',
                'state'=>'dispatched',
                'requested_by'=>$u,
                'dispatched_by'=>$u,
                'dispatched_at'=>$relTime(-1,'09:00:00'),
            ];
        }
        $transferIds=addMany('transfers',$trfRows);
        $transferReservations=[];$movedBySource=[];
        foreach($transferIds as $idx=>$transferId){
            $source=$warehouses[($idx+1)%2];
            $balance=$opsBalances[$source]??null;
            if(!$balance) continue;
            $transferReservations[]=['balance_id'=>$balance['id'],'transfer_id'=>$transferId,'qty'=>'10.000','state'=>'issued'];
            $movedBySource[$source]=bcadd($movedBySource[$source]??'0','10.000',3);
        }
        addMany('reservations',$transferReservations);
        foreach($movedBySource as $source=>$qty){
            $balance=$opsBalances[$source];
            change('stock_balances',$balance['id'],['on_hand'=>bcsub((string)$balance['on_hand'],$qty,3)]);
        }
    }

    // 4. Procurement: 42 urgent requests
    if(!one('purchase_requests')){
        $prRows=[];
        for($i=1;$i<=42;$i++){
            $prRows[]=[
                'code'=>sprintf('PR-SMP-%03d',$i),
                'branch_id'=>$branchIds[($i-1)%4],
                'product_id'=>$productIds[$i%count($productIds)],
                'reason'=>'Urgent peak season stock replenishment',
                'qty'=>'20.000',
                'state'=>'open',
            ];
        }
        addMany('purchase_requests',$prRows);
    }

    // 2. Repair & Warranty: 124 requests (47 unresolved, 77 completed)
    $ticketIds=array_column(many('tickets'),'id');
    if(!$ticketIds){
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
        $ticketRows=[];
        for($i=1;$i<=124;$i++){
            $unresolved=$i<=47;
            $state=$unresolved?$unresolvedStates[($i-1)%count($unresolvedStates)]:'completed';
            $mIdx=($i-1)%count($models);
            $techId=$techIds[($i-1)%count($techIds)];
            $warranty=$i%5===0?'unverified':($i%2===0?'expired':'valid');
            $coverage=$warranty==='valid'?'warranty':($warranty==='expired'?'non_warranty':'pending');
            $ticketRows[]=[
                'code'=>codeFor('REP'),'branch_id'=>$branchIds[($i-1)%4],'customer_id'=>$customerIds[($i-1)%count($customerIds)],
                'serial_no'=>sprintf('NEG-%s-%04d',strtoupper(substr($cats[$mIdx],0,3)),$i),
                'equipment_model'=>$models[$mIdx],'equipment_category'=>$cats[$mIdx],
                'service_type'=>$i%3===0?'Preventive Maintenance':($warranty==='valid'?'Warranty Repair':'Out-of-Warranty Repair'),
                'urgent'=>$i<=20?1:0,'problem'=>$issues[$mIdx],'warranty_result'=>$warranty,'coverage'=>$coverage,
                'assigned_technician_id'=>$techId,'msu_unit'=>sprintf('MSU-%02d',1+(($i-1)%6)),
                'scheduled_date'=>$unresolved?$day1:$today,'state'=>$state,'opened_by'=>$u,
                'completed_at'=>$state==='completed'?now():null,
            ];
        }
        $ticketIds=addMany('tickets',$ticketRows);
    }

    // 3. Technician Scheduling: 21 conflicts
    if(!one('visits',['conflict_flagged'=>1]) && $ticketIds){
        $visitRows=[];
        for($i=1;$i<=21;$i++){
            $cDate=$i%2===0?$day2:$day1;
            $visitRows[]=[
                'code'=>codeFor('VIS'),'ticket_id'=>$ticketIds[($i-1)%count($ticketIds)],'technician_id'=>$techIds[($i-1)%count($techIds)],
                'vehicle_id'=>null,'msu_unit'=>sprintf('MSU-%02d',1+(($i-1)%6)),'scheduled_date'=>$cDate,
                'starts_at'=>$cDate.' 08:00:00','ends_at'=>$cDate.' 12:00:00','state'=>'assigned',
                'assigned_by'=>$u,'conflict_flagged'=>1,'conflict_reason'=>'Overlaps approved HR leave on '.$cDate,
            ];
        }
        addMany('visits',$visitRows);
    }

    // 5. Quality & Complaints: 32 complaints
    if(!one('complaints') && $ticketIds && $batchIds){
        $cmpRows=[];
        for($i=1;$i<=32;$i++){
            $cmpRows[]=[
                'code'=>sprintf('CMP-SMP-%03d',$i),'ticket_id'=>$ticketIds[($i-1)%count($ticketIds)],
                'customer_id'=>$customerIds[($i-1)%count($customerIds)],'batch_id'=>$batchIds[($i-1)%count($batchIds)],
                'branch_id'=>$branchIds[($i-1)%4],'issue'=>'Batch quality complaint #'.$i,
                'state'=>'open','opened_by'=>$u,
            ];
        }
        addMany('complaints',$cmpRows);
    }

    audit('SAMPLE_DATA_SEEDED',9);
}
