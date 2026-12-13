<?php
declare(strict_types=1);
function saleInfo(array $unit): array {
    $item=must('shipment_items',$unit['shipment_item_id']);
    $reservation=must('reservations',$item['reservation_id']);
    $line=must('sales_lines',$reservation['sales_line_id']);
    $order=must('sales_orders',$line['order_id']);
    $balance=must('stock_balances',$reservation['balance_id']);
    $product=must('products',$line['product_id']);
    return $unit+['branch_id'=>$order['branch_id'],'customer_id'=>$order['customer_id'],'order_code'=>$order['code'],
        'sales_line_id'=>$line['id'],'receipt_id'=>$balance['receipt_id'],'product_id'=>$line['product_id'],
        'equipment_model'=>$product['name'],'equipment_category'=>$product['category']];
}
function readResource(string $name,int $id): mixed {
    global $user,$permissions;
    $b=branch();
    if($name==='me') return array_intersect_key($user,array_flip(['id','username','full_name','role','branch_id','work_email']))+['permissions'=>$permissions,'scope_branch'=>$b];
    if($name==='dashboard') return dashboard();
    if($name==='repair_context'){
        permit('service manage field overview');
        if(getenv('AIES_DB')!=='aies_test' && getenv('AIES_SAMPLE_DATA')!=='0') ensureCaseStudySeeded(uid());
        $allBranches=can('overview')&&!isset($_GET['branch']);
        $allTickets=many('tickets',$allBranches?[]:['branch_id'=>$b],['projection'=>['id'=>1,'state'=>1,'branch_id'=>1]]);
        $unresolved=0; $awaiting=0; $ticketBranch=[];
        foreach($allTickets as $tk){
            $ticketBranch[$tk['id']]=$tk['branch_id'];
            if(in_array($tk['state'],['pending','ready','assigned','in_repair','awaiting_parts'],true)) $unresolved++;
            if($tk['state']==='awaiting_parts') $awaiting++;
        }
        $flaggedConflicts=count(many('visits',['conflict_flagged'=>1,'state'=>['IN'=>['assigned','started']]],['projection'=>['id'=>1]]));
        $preventedAudits=count(many('audit_events',['action_code'=>'TECH_CONFLICT_PREVENTED'],['projection'=>['id'=>1]]));
        $conflicts=$flaggedConflicts+$preventedAudits;
        $overdue=count(many('assets',($allBranches?[]:['branch_id'=>$b])+['active'=>1,'next_due_on'=>['<'=>today()]],['projection'=>['id'=>1]]));
        $branchMap=[];
        foreach(many('branches') as $br) $branchMap[$br['id']]=$br['name'];
        $empMap=[];
        foreach(many('employees',['active'=>1]) as $em) $empMap[$em['id']]=$em;
        $skillMap=[];
        foreach(many('skills') as $sk) $skillMap[$sk['id']]=$sk['name'];
        $techSkills=[];
        foreach(many('technician_skills') as $ts){
            if(isset($skillMap[$ts['skill_id']])) $techSkills[$ts['technician_id']][]=$skillMap[$ts['skill_id']];
        }
        $techs=[];
        foreach(many('technicians',['active'=>1]) as $k){
            $emp=$empMap[$k['employee_id']]??null;
            if(!$emp) continue;
            $techs[]=$k+['full_name'=>$emp['full_name'],'branch_id'=>$emp['branch_id'],
                'branch_name'=>$branchMap[$emp['branch_id']]??'—','skills'=>$techSkills[$k['id']]??[]];
        }
        $leaves=many('leave_periods',['state'=>'approved']);
        $visits=[];
        foreach(many('visits',['state'=>['IN'=>['assigned','started']]]) as $vis){
            $tBranch=$ticketBranch[$vis['ticket_id']]??null;
            if($tBranch===null){
                $tk=one('tickets',['id'=>$vis['ticket_id']],['projection'=>['branch_id'=>1]]);
                $tBranch=$tk['branch_id']??null;
            }
            if($tBranch===null) continue;
            $visits[]=$vis+[
                'branch_id'=>$tBranch,
                'branch_name'=>$branchMap[$tBranch]??'—',
                'scheduled_date'=>$vis['scheduled_date']??substr($vis['starts_at'],0,10)
            ];
        }
        return [
            'kpis'=>['unresolved'=>$unresolved,'awaiting_parts'=>$awaiting,'conflicts_prevented'=>$conflicts,'overdue_alerts'=>$overdue],
            'all_technicians'=>$techs,
            'all_leaves'=>$leaves,
            'all_visits'=>$visits,
        ];
    }
    if(can('audit')&&!in_array($name,['branches','notifications','audit_events','roles','permissions','role_permissions'],true)) throw new ApiError('Summary access only',403);
    if($name==='suggest') return suggest($id);
    $access=[
        'branches'=>'*',
        'roles'=>'admin',
        'permissions'=>'admin',
        'role_permissions'=>'admin',
        'branch_grants'=>'admin',
        'employees'=>'admin hr manage',
        'users'=>'admin',
        'registrations'=>'admin',
        'reset_requests'=>'admin',
        'audit_events'=>'admin audit',
        'notifications'=>'*',
        'products'=>'stock inspect service overview',
        'customers'=>'sales service warehouse manage overview',
        'suppliers'=>'buy inspect warehouse service overview',
        'stock_policies'=>'stock overview',
        'sales_orders'=>'sales service warehouse manage overview',
        'sales_lines'=>'sales service warehouse manage overview',
        'shipments'=>'sales service warehouse manage overview',
        'sold_units'=>'service sales overview',
        'transfers'=>'warehouse manage overview',
        'stock_movements'=>'warehouse overview',
        'reservations'=>'warehouse sales overview',
        'purchase_requests'=>'buy warehouse sales overview',
        'purchase_orders'=>'buy warehouse inspect overview',
        'purchase_lines'=>'buy warehouse inspect overview',
        'receipts'=>'warehouse inspect buy overview',
        'inspections'=>'inspect warehouse buy overview',
        'supplier_returns'=>'buy warehouse inspect overview',
        'complaints'=>'service inspect overview',
        'nonconformances'=>'service inspect buy overview',
        'tickets'=>'service field manage overview',
        'technicians'=>'hr manage overview',
        'skills'=>'hr manage overview',
        'visits'=>'field manage hr overview',
        'service_reports'=>'field manage service overview',
        'assets'=>'maintain overview',
        'work_orders'=>'maintain overview',
        'stock'=>'stock service inspect overview',
        'attendance'=>'hr manage admin','leave_periods'=>'hr manage admin',
        'technician_shifts'=>'hr manage admin','technician_skills'=>'hr manage admin',
        'ticket_history'=>'service manage overview','ticket_skills'=>'service manage overview','warranty_decisions'=>'service manage overview'
    ];
    check(isset($access[$name]),'Unknown resource',404);
    if($access[$name]!=='*') permit($access[$name]);
    $allBranches=can('overview')&&!isset($_GET['branch']);
    $filter=$id?['id'=>$id]:[];
    if(!$allBranches && (in_array($name,['sales_orders','purchase_requests','purchase_orders','stock_policies','receipts','complaints','tickets','assets'],true)
        ||($name==='employees'&&!can('admin')))) $filter['branch_id']=$b;
    if($name==='notifications') $filter['user_id']=uid();
    if($name==='transfers'&&!$allBranches) $filter['OR']=[['source_id'=>$b],['destination_id'=>$b]];
    if(!$id && isset($_GET['state']) && is_string($_GET['state'])){
        if($name!=='stock' && !in_array('state',tableColumns()[$name],true)) return [];
        $filter['state']=$_GET['state'];
    }
    $offset=$id?0:max(0,(int)($_GET['offset']??0));
    $out=[];
    $dbPaged=!$id && in_array($name,['sales_orders','purchase_requests','purchase_orders','receipts','complaints','assets','transfers','audit_events'],true);
    $queryOpts=['sort'=>['id'=>-1]]+($dbPaged?['skip'=>$offset,'limit'=>100]:[]);
    if($dbPaged) $offset=0;
    $records=$name==='stock'?stockRows($allBranches?null:$b,null,null,$id?:null):many($name,$filter,$queryOpts);
    $visitByTicket=[]; $techEmp=[]; $empName=[]; $custName=[]; $branchName=[];
    if($name==='tickets'){
        foreach(many('visits',['state'=>['<>'=>'cancelled']],['sort'=>['id'=>-1]]) as $vis){
            $visitByTicket[$vis['ticket_id']]??=$vis;
        }
        foreach(many('technicians') as $tk) $techEmp[$tk['id']]=$tk['employee_id'];
        foreach(many('employees') as $em) $empName[$em['id']]=$em['full_name'];
        foreach(many('customers') as $cu) $custName[$cu['id']]=$cu['name'];
        foreach(many('branches') as $br) $branchName[$br['id']]=$br['name'];
    }
    foreach($records as $x){
        $scope=$b;
        switch($name){
        case 'users':
            $resend=false;
            if($x['state']==='active'){
                $resend=$x['password_hash']===null
                    ? (bool)one('credentials',['user_id'=>$x['id'],'kind'=>'temporary','consumed_at'=>null,'revoked_at'=>null,'request_id'=>null,'issued_by'=>['<>'=>null]])
                    : (bool)one('registrations',['user_id'=>$x['id'],'state'=>'active']);
            }
            $employee=must('employees',$x['employee_id']);
            $x=array_intersect_key($x,array_flip(['id','username','work_email','role_id','branch_id','state','last_login_at','locked_until']))
                +['role'=>must('roles',$x['role_id'])['name'],'employee_no'=>$employee['employee_no'],'full_name'=>$employee['full_name']];
            $x['can_resend']=$resend;
            if(isset($_GET['q'])&&is_string($_GET['q'])&&stripos($x['username'].' '.$x['employee_no'].' '.$x['full_name'],$_GET['q'])===false) continue 2;
            break;
        case 'registrations':
            unset($x['password_hash']);
            $emp=one('employees',['employee_no'=>$x['employee_no']??'','branch_id'=>$x['requested_branch_id'],'active'=>1]);
            $x['requested_role']=must('roles',$x['requested_role_id'])['name'];
            $x['requested_branch']=must('branches',$x['requested_branch_id'])['name'];
            $x['employee_match']=(bool)$emp;
            $x['employee_name']=$emp['full_name']??null;
            break;
        case 'reset_requests': $x['work_email']=$x['user_id']?must('users',$x['user_id'])['work_email']:null; break;
        case 'sales_orders': $x['customer']=must('customers',$x['customer_id'])['name'];break;
        case 'sales_lines': case 'shipments':
            $scope=must('sales_orders',$x['order_id'])['branch_id'];
            if($name==='sales_lines'){
                $p=must('products',$x['product_id']);
                $x+=['product'=>$p['name'],'unit'=>$p['unit']];
            }
            break;
        case 'sold_units': $x=saleInfo($x); $scope=$x['branch_id'];break;
        case 'stock_movements': case 'reservations':
            $s=must('stock_balances',$x['balance_id']);
            $scope=$s['branch_id'];
            $x['batch_id']=must('receipts',$s['receipt_id'])['batch_id'];break;
        case 'purchase_orders': $x['supplier']=must('suppliers',$x['supplier_id'])['name']; break;
        case 'purchase_lines':
            $scope=must('purchase_orders',$x['po_id'])['branch_id'];
            $x['product']=must('products',$x['product_id'])['name'];
            $x['received']=totalQty('receipts',['po_line_id'=>$x['id']]);break;
        case 'receipts': case 'complaints': $x+=must('batches',$x['batch_id']);break;
        case 'inspections': case 'supplier_returns': $scope=must('receipts',$x['receipt_id'])['branch_id'];break;
        case 'nonconformances':
            $scope=$x['complaint_id']?must('complaints',$x['complaint_id'])['branch_id']:
                must('receipts',must('inspections',$x['inspection_id'])['receipt_id'])['branch_id'];break;
        case 'tickets':
            if(can('field')){
                $tech=one('technicians',['employee_id'=>$user['employee_id']]);
                if(!$tech||!one('visits',['ticket_id'=>$x['id'],'technician_id'=>$tech['id'],'state'=>['<>'=>'cancelled']])) continue 2;
            }
            if(can('overview')&&!isset($_GET['branch'])) $scope=$b;
            $x['customer']=$custName[$x['customer_id']]??must('customers',$x['customer_id'])['name'];
            $x['branch']=$branchName[$x['branch_id']]??must('branches',$x['branch_id'])['name'];
            $visit=$visitByTicket[$x['id']]??null;
            $techId=$x['assigned_technician_id']??($visit['technician_id']??null);
            $x['assigned_tech_name']=$techId?($empName[$techEmp[$techId]??0]??null):null;
            $x['msu_unit']=$x['msu_unit']??($visit['msu_unit']??null);
            $x['scheduled_date']=$x['scheduled_date']??($visit['scheduled_date']??($visit?substr($visit['starts_at'],0,10):null));
            break;
        case 'ticket_history': case 'ticket_skills': case 'warranty_decisions':
            $scope=must('tickets',$x['ticket_id'])['branch_id'];break;
        case 'visits': case 'service_reports':
            $v=$name==='visits'?$x:must('visits',$x['visit_id']);
            if(can('field')&&must('technicians',$v['technician_id'])['employee_id']!==$user['employee_id']) continue 2;
            $t=must('tickets',$v['ticket_id']);
            $scope=$t['branch_id'];
            $x+=['ticket'=>$t['code'],'customer'=>must('customers',$t['customer_id'])['name'],
                'vehicle'=>$v['vehicle_id']?must('assets',$v['vehicle_id'])['code']:($v['msu_unit']??'—')];break;
        case 'technicians': case 'attendance': case 'technician_shifts': case 'technician_skills': case 'leave_periods':
            $k=$name==='technicians'?$x:must('technicians',$x['technician_id']);
            $e=must('employees',$k['employee_id']);
            $scope=$e['branch_id']; $x['full_name']=$e['full_name'];break;
        case 'assets':
            $x['flag']=$x['next_due_on']<today()?'overdue':($x['next_due_on']<=gmdate('Y-m-d',strtotime(today().' +7 days'))?'due':'ok');break;
        case 'work_orders':
            $asset=must('assets',$x['asset_id']);
            $scope=$asset['branch_id'];$x['asset']=$asset['code'];break;
        }
        if(!$allBranches && $scope!==$b) continue;
        if($id) return $x;
        if($offset>0){$offset--;continue;}
        $out[]=$x;
        if(count($out)===100) break;
    }
    check(!$id,'Record unavailable',404);
    return $out;
}
function dashboard(): array {
    global $user;
    $seeded=(bool)one('audit_events',['action_code'=>'SAMPLE_DATA_SEEDED'],['projection'=>['id'=>1]]);
    if(getenv('AIES_DB')!=='aies_test' && getenv('AIES_SAMPLE_DATA')!=='0' && !$seeded){
        ensureCaseStudySeeded(uid());
        $seeded=true;
    }
    $b=branch(); $day=today();
    $scope=can('overview')&&!isset($_GET['branch'])?[]:['branch_id'=>$b];
    $data=['unread'=>count(many('notifications',['user_id'=>uid(),'read_at'=>null],['projection'=>['id'=>1]]))];
    $data['has_sample_data']=$seeded;
    $data['roles_count']=count(many('roles',[],['projection'=>['id'=>1]]));
    if(can('sales warehouse manage overview')) $data['orders']=count(many('sales_orders',$scope+['state'=>['NOT IN'=>['cancelled','delivered']]]));
    if(can('warehouse overview')) $data['transfers']=count(many('transfers',($scope?['destination_id'=>$b]:[])+['state'=>['IN'=>['in_transit','dispatched']]]));
    $stock=[];$near=[];
    if(can('stock inspect overview')){
        foreach(stockRows($scope?$b:null) as $s){
            if($s['quality_state']!=='approved'||$s['expired']>0) continue;
            $key=$s['branch_id'].'-'.$s['product_id'];
            $stock[$key]??=array_intersect_key($s,array_flip(['product_id','branch_id','unit']))+['available'=>'0'];
            $stock[$key]['available']=bcadd($stock[$key]['available'],$s['available'],3);
            if($s['on_hand']>0&&$s['expiry_on']&&$s['expiry_on']<=gmdate('Y-m-d',strtotime($day.' +30 days'))) $near[$s['batch_id']]=1;
        }
        if(can('stock overview')) $data['stock']=array_values($stock);
    }
    if(can('warehouse inspect overview')){
        $data['held']=count(many('receipts',$scope+['quality_state'=>'hold']));
        $data['rejected']=count(many('receipts',$scope+['quality_state'=>'rejected']));
        $data['near_expiry']=count($near);
    }
    if(can('buy warehouse inspect overview')) $data['purchase_orders']=count(many('purchase_orders',$scope+['state'=>['<>'=>'received']]));
    if(can('buy overview')){
        $data['requests']=count(many('purchase_requests',$scope+['state'=>'open']));
        $data['shortages']=0;
        foreach(many('stock_policies',$scope) as $p) if(($stock[$p['branch_id'].'-'.$p['product_id']]['available']??0)<=$p['reorder_point']) $data['shortages']++;
    }
    if(can('service overview')){
        $data['tickets_total']=count(many('tickets',$scope));
        $data['repairs']=count(many('tickets',$scope+['state'=>['NOT IN'=>['completed','closed']]]));
        $data['complaints']=count(many('complaints',$scope+['state'=>'open']));
        $data['recent_sales']=count(many('sales_orders',$scope+['created_at'=>['>='=>gmdate('Y-m-d H:i:s',time()-2592000)]]));
    }
    if(can('manage overview')){
        $data['exceptions']=count(many('tickets',$scope+['state'=>'pending']));
        $data['unassigned']=count(many('tickets',$scope+['state'=>'ready']));
        $data['conflicts']=count(many('visits',['conflict_flagged'=>1,'state'=>['IN'=>['assigned','started']]]));
    }
    if(can('maintain overview')){
        $data['overdue']=count(many('assets',$scope+['active'=>1,'next_due_on'=>['<'=>$day]]));
        $data['due']=count(many('assets',$scope+['active'=>1,'next_due_on'=>['<='=>gmdate('Y-m-d',strtotime($day.' +7 days'))]]));
        $data['work_orders']=count(many('work_orders',['state'=>'open','asset_id'=>['IN'=>array_column(many('assets',$scope),'id')]]));
    }
    if(can('field')){
        $tech=one('technicians',['employee_id'=>$user['employee_id']]);
        $filter=['technician_id'=>$tech['id']??0,'state'=>['IN'=>['assigned','started']]];
        $data['assigned']=count(many('visits',$filter));
        $data['upcoming']=count(many('visits',$filter+['starts_at'=>['>='=>now()]]));
    }
    if(can('hr')){
        $ids=array_column(many('employees',['branch_id'=>$b,'active'=>1]),'id');
        $staff=array_column(many('technicians',['employee_id'=>['IN'=>$ids],'active'=>1]),'id');
        $filter=['technician_id'=>['IN'=>$staff]];
        $data['roster']=count($staff);
        $data['present']=count(many('attendance',$filter+['work_date'=>$day,'status'=>'present']));
        $data['leave']=count(many('leave_periods',$filter+['state'=>'approved','starts_at'=>['<='=>now()],'ends_at'=>['>'=>now()]]));
        $data['renewals']=count(many('technician_skills',$filter+['renewal_on'=>['>='=>substr($day,0,7).'-01','<='=>date('Y-m-t',strtotime($day))]]));
    }
    if(can('admin')){
        foreach(['products','suppliers','customers','branches'] as $key) $data[$key]=count(many($key,['active'=>1]));
        $data['accounts']=count(many('registrations',['state'=>'pending']));
        $data['resets']=count(many('reset_requests',['state'=>'pending']));
    }
    if(can('admin audit')) $data['audit']=count(many('audit_events',[],['projection'=>['id'=>1]]));
    return $data;
}
function writeResource(string $name,int $id,string $method): array {
    $catalog=[
        'branches'=>['admin','code:short name timezone_name:zone'],
        'products'=>['admin','sku:short name category:short unit:short expiry_tracked:bool serialized:bool warranty_months:int'],
        'customers'=>['admin','code:short name email:email? phone:short? delivery_address:long?'],
        'suppliers'=>['admin','code:short name email:email? phone:short?'],
        'employees'=>['admin','employee_no:short full_name branch_id:id'],
        'assets'=>['maintain admin','code:short name asset_type:short interval_days:id last_service_on:date? next_due_on:date'],
        'stock_policies'=>['buy admin','product_id:id reorder_point:amount target_qty:amount'],
        'skills'=>['hr admin','name'],
        'technicians'=>['hr admin','employee_id:id'],
        'attendance'=>['hr','technician_id:id work_date:date status:short checked_in_at:time?'],
        'technician_shifts'=>['hr','technician_id:id starts_at:time ends_at:time'],
        'leave_periods'=>['hr','technician_id:id starts_at:time ends_at:time state:short'],
        'technician_skills'=>['hr','technician_id:id skill_id:id valid_from:date valid_until:date? renewal_on:date?'],
        'branch_grants'=>['admin','user_id:id branch_id:id access_level:short']
    ];
    if(!isset($catalog[$name])){
        check($method==='POST','Action requires POST',405);
        if($name==='read_all'){
            modify('notifications',['user_id'=>uid(),'read_at'=>null],['read_at'=>now()]);
            return ['updated'=>true];
        }
        return operation($name,$id);
    }
    [$access,$spec]=$catalog[$name];
    permit($access);
    check(($method==='POST')===($id===0),'Specify id for updates or deletes');
    if($id){
        readResource($name,$id);
        $old=must($name,$id);
    }
    if($method==='DELETE'){
        if($name==='branch_grants') removeRows('branch_grants',['id'=>$id]);
        else {
            check(isset($old['active']),'Archive unavailable',405);
            if($name==='branches') check(!one('users',['branch_id'=>$id]),'Branch in use',409);
            if($name==='employees') check(!one('users',['employee_id'=>$id]),'Deactivate associated account first',409);
            change($name,$id,['active'=>0]);
        }
        return ['id'=>$id];
    }
    $data=fields($spec,(bool)$id);
    if(!$id && in_array($name,['branches','employees','customers','products','suppliers','assets','technicians'],true)) $data['active']=1;
    if(in_array($name,['assets','stock_policies','technician_shifts'],true)) $data['branch_id']=branch();
    if(in_array($name,['attendance','leave_periods','technician_skills'],true)) $data['recorded_by']=uid();
    if(isset($data['technician_id'])) must('employees',['id'=>must('technicians',$data['technician_id'])['employee_id'],'branch_id'=>branch()]);
    if(isset($data['employee_id'])) must('employees',['id'=>$data['employee_id'],'branch_id'=>branch(),'active'=>1]);
    if(isset($data['access_level'])) check(in_array($data['access_level'],['view','work'],true));
    if(isset($data['status'])) check(in_array($data['status'],['present','absent'],true));
    if(isset($data['state'])) check(in_array($data['state'],['approved','cancelled'],true));
    if($id && $name==='assets' && isset($data['next_due_on'])) check(!one('work_orders',['asset_id'=>$id,'state'=>'open']),'Close the open work order first',409);
    if($id && $name==='employees' && isset($data['branch_id']) && $data['branch_id']!==$old['branch_id']) check(!one('users',['employee_id'=>$id]),'Use account administration to move employees',409);
    $merged=$data+($old??[]);
    if(isset($merged['starts_at'])) check($merged['starts_at']<$merged['ends_at'],'Invalid time range');
    if(isset($merged['valid_until'])) check($merged['valid_until']>=$merged['valid_from'],'Invalid date range');
    if(isset($merged['target_qty'])) check($merged['target_qty']>=$merged['reorder_point'],'Invalid stock policy');
    if(isset($merged['interval_days'])) check($merged['interval_days']<=36500,'Invalid interval');
    if($id) change($name,$id,$data);
    else $id=add($name,$data);
    if($name==='stock_policies') reorder($data['product_id']??$old['product_id']);
    return ['id'=>$id];
}
