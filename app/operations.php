<?php
declare(strict_types=1);
function stockRows(?int $branchId,?int $product=null,?int $batch=null,?int $id=null): array {
    $rows=[];
    $filter=array_filter(['branch_id'=>$branchId,'id'=>$id]);
    foreach(many('stock_balances',$filter) as $s){
        $r=must('receipts',$s['receipt_id']);
        $a=must('batches',$r['batch_id']);
        if(($product&&$a['product_id']!==$product)||($batch&&$a['id']!==$batch)) continue;
        $p=must('products',$a['product_id']);
        $expired=$a['expiry_on']&&$a['expiry_on']<today();
        $rows[]=$s+['batch_id'=>$a['id'],'quality_state'=>$r['quality_state'],'received_at'=>$r['received_at'],
            'available'=>!$expired&&$r['quality_state']==='approved'?bcsub((string)$s['on_hand'],(string)$s['reserved'],3):'0',
            'expired'=>$expired?$s['on_hand']:0,'held'=>!$expired&&$r['quality_state']==='hold'?$s['on_hand']:0,
            'name'=>$p['name'],'unit'=>$p['unit']]+$a;
    }
    usort($rows,fn($a,$b)=>[$a['expiry_on']??'9999-12-31',$a['received_at'],$a['id']]<=>[$b['expiry_on']??'9999-12-31',$b['received_at'],$b['id']]);
    return $rows;
}
function activeAllocations(array $filter): array {
    $rows=[];
    foreach(many('reservations',$filter) as $v){
        $s=must('stock_balances',$v['balance_id']);
        $r=must('receipts',$s['receipt_id']);
        $a=must('batches',$r['batch_id']);
        $rows[]=$v+['receipt_id'=>$r['id'],'expiry_on'=>$a['expiry_on'],'quality_state'=>$r['quality_state']];
    }
    return $rows;
}
function balanceDelta(int $id,string $field,string $delta): void {
    $s=must('stock_balances',$id);
    $s[$field]=bcadd((string)$s[$field],$delta,3);
    check(bccomp((string)$s['reserved'],'0',3)>=0&&bccomp((string)$s['on_hand'],(string)$s['reserved'],3)>=0,'Stock conflict',409);
    change('stock_balances',$id,[$field=>$s[$field]]);
}
function inState(array $row,string $allowed): void {
    check(in_array($row['state'],explode(' ',$allowed),true),'Invalid transition',409);
}
function product(int $id,$qty): array {
    $p=must('products',['id'=>$id,'active'=>1]);
    check(!$p['serialized']||bccomp((string)$qty,bcadd((string)$qty,'0',0),3)===0,'Whole units required');
    return $p;
}
function moveStock(int $balance,string $qty,string $direction,string $event,string $key,array $links=[]): void {

    balanceDelta($balance,'on_hand',$direction==='in'?$qty:'-'.$qty);
    add('stock_movements',$links+['balance_id'=>$balance,'qty'=>$qty,'direction'=>$direction,'event_type'=>$event,'actor_id'=>uid(),'event_key'=>$event.'-'.$key]);
}
function reserveQty(int $product,string $qty,?int $line,?int $transfer=null,?int $batch=null): string {
    $lots=stockRows(branch(),$product,$batch);
    foreach($lots as $lot){
        if($lot['available']<=0) continue;
        if(bccomp($qty,'0',3)<=0) break;
        $take=bccomp($qty,$lot['available'],3)<0?$qty:$lot['available'];
        add('reservations',['balance_id'=>$lot['id'],'sales_line_id'=>$line,'transfer_id'=>$transfer,'qty'=>$take,'state'=>'active']);
        balanceDelta($lot['id'],'reserved',(string)$take);
        $qty=bcsub($qty,$take,3);
    }
    return $qty;
}
function replenish(int $product): void {
    $b=branch();
    foreach(many('sales_orders',['branch_id'=>$b,'state'=>'shortage'],['sort'=>['id'=>1]]) as $order){
        $line=one('sales_lines',['order_id'=>$order['id'],'product_id'=>$product]);
        if(!$line) continue;
        $line['oid']=$order['id'];
        $allocated=totalQty('reservations',['sales_line_id'=>$line['id'],'state'=>'active']);
        $left=reserveQty($product,bcsub($line['qty'],$allocated,3),$line['id']);
        if($left==0){
            change('sales_orders',$line['oid'],['state'=>'reserved']);
            modify('purchase_requests',['sales_line_id'=>$line['id'],'state'=>'open'],['state'=>'fulfilled']);
        } else modify('purchase_requests',['sales_line_id'=>$line['id'],'state'=>'open'],['qty'=>$left]);
    }
}
function reorder(int $product): void {
    $b=branch();
    $p=one('stock_policies',['branch_id'=>$b,'product_id'=>$product]);
    if(!$p) return;
    $avail='0';
    foreach(stockRows($b,$product) as $row) $avail=bcadd($avail,$row['available'],3);
    if($avail>$p['reorder_point']) return;
    $covered=totalQty('purchase_requests',['branch_id'=>$b,'product_id'=>$product,'state'=>['$in'=>['open','ordered']]]);
    $qty=bcsub(bcsub($p['target_qty'],$avail,3),$covered,3);
    if($qty>0) add('purchase_requests',['code'=>codeFor('REQ'),'product_id'=>$product,'branch_id'=>$b,'reason'=>'reorder','qty'=>$qty,'state'=>'open']);
}
function operation(string $action,int $id): array {
    global $input;
    $b=branch(); $u=uid();
    switch($action){
    case 'order':
        permit('sales');
        $d=fields('customer_id:id product_id:id qty:qty delivery_note:long?');
        must('customers',['id'=>$d['customer_id'],'active'=>1]);
        $p=$d['product_id']; $q=(string)$d['qty'];
        product($p,$q);
        $id=add('sales_orders',['code'=>codeFor('ORD'),'branch_id'=>$b,'customer_id'=>$d['customer_id'],'delivery_note'=>$d['delivery_note'],'state'=>'reserved','created_by'=>$u,'confirmed_at'=>now()]);
        $line=add('sales_lines',['order_id'=>$id,'product_id'=>$p,'qty'=>$q]);
        $left=reserveQty($p,$q,$line);
        if($left>0){
            change('sales_orders',$id,['state'=>'shortage']);
            $request=add('purchase_requests',['code'=>codeFor('REQ'),'branch_id'=>$b,'product_id'=>$p,'sales_line_id'=>$line,'reason'=>'shortage','qty'=>$left,'state'=>'open']);
            alert('buy','Stock shortage','New purchase request','SCR-07',$request);
        }
        reorder($p);
        return ['id'=>$id,'shortfall'=>$left,'request_id'=>$request??null];
    case 'cancel':
    case 'pack':
    case 'dispatch':
    case 'deliver':
        permit($action==='cancel'?'sales warehouse':'warehouse');
        $order=must('sales_orders',['id'=>$id,'branch_id'=>$b]);
        inState($order,['cancel'=>'reserved shortage packed','pack'=>'reserved','dispatch'=>'packed','deliver'=>'dispatched'][$action]);
        $line=must('sales_lines',['order_id'=>$id]);
        $res=activeAllocations(['sales_line_id'=>$line['id'],'state'=>'active']);
        $state=['cancel'=>'cancelled','pack'=>'packed','dispatch'=>'dispatched','deliver'=>'delivered'][$action];
        if($action==='pack'){
            $sid=add('shipments',['code'=>codeFor('SHIP'),'order_id'=>$id,'state'=>$state,'delivery_note'=>$order['delivery_note'],'packed_by'=>$u,'packed_at'=>now()]);
        }
        if($action==='cancel') modify('purchase_requests',['sales_line_id'=>$line['id'],'state'=>'open'],['state'=>'cancelled']);
        $serials=$input['serials']??[];
        check(is_array($serials)&&array_is_list($serials));
        if($action==='dispatch'){
            $p=product($line['product_id'],$line['qty']);
            check(count($serials)===($p['serialized']?(int)$line['qty']:0),'Supply one serial per serialized unit');
        }
        foreach($res as $r){
            if($action!=='cancel') check($r['quality_state']==='approved'&&(!$r['expiry_on']||$r['expiry_on']>=today()),'Batch unavailable',409);
            if($action==='pack'){
                add('shipment_items',['shipment_id'=>$sid,'reservation_id'=>$r['id'],'qty'=>$r['qty']]);
                continue;
            }
            balanceDelta($r['balance_id'],'reserved','-'.$r['qty']);
            change('reservations',$r['id'],['state'=>$action==='cancel'?'released':'issued','released_at'=>now()]);
            if($action==='dispatch'){
                $item=must('shipment_items',['reservation_id'=>$r['id']])['id'];
                moveStock($r['balance_id'],$r['qty'],'out','sale',(string)$item,['reservation_id'=>$r['id'],'shipment_item_id'=>$item]);
                if($p['serialized']) for($i=0;$i<(int)$r['qty'];$i++){
                    $serial=array_shift($serials);
                    check(is_string($serial)&&trim($serial)!==''&&mb_strlen($serial)<=255,'Invalid serial');
                    $start=new DateTimeImmutable(today());
                    $month=$start->modify('first day of this month')->modify('+'.$p['warranty_months'].' months');
                    $expiry=$month->format('Y-m-').min($start->format('d'),$month->format('t'));
                    add('sold_units',['serial_no'=>trim($serial),'shipment_item_id'=>$item,'sold_on'=>today(),'warranty_until'=>$expiry]);
                }
            }
        }
        if($action==='dispatch') modify('shipments',['order_id'=>$id],['state'=>$state,'dispatched_at'=>now(),'dispatched_by'=>$u]);
        if($action==='deliver') modify('shipments',['order_id'=>$id],['state'=>$state,'delivered_at'=>now()]);
        if($action==='cancel') modify('shipments',['order_id'=>$id],['state'=>$state]);
        change('sales_orders',$id,['state'=>$state]+($action==='cancel'?['cancelled_at'=>now()]:[]));
        if($action==='cancel') replenish($line['product_id']);
        break;
    case 'transfer':
        permit('warehouse');
        $d=fields('destination_id:id batch_id:id qty:qty');
        check($b!==$d['destination_id']);
        must('branches',['id'=>$d['destination_id'],'active'=>1]);
        $p=must('batches',$d['batch_id'])['product_id'];
        product($p,$d['qty']);
        $id=add('transfers',$d+['code'=>codeFor('TRF'),'product_id'=>$p,'source_id'=>$b,'state'=>'requested','requested_by'=>$u]);
        check(reserveQty($p,(string)$d['qty'],null,$id,$d['batch_id'])==0,'Insufficient eligible stock',409);
        reorder($p);
        break;
    case 'send_transfer':
    case 'receive_transfer':
        permit('warehouse');
        $send=$action==='send_transfer';
        $t=must('transfers',['id'=>$id,($send?'source_id':'destination_id')=>$b]);
        inState($t,$send?'requested':'dispatched');
        foreach(activeAllocations(['transfer_id'=>$id]) as $v){
            $links=['reservation_id'=>$v['id'],'transfer_id'=>$id];
            if($send){
                check($v['quality_state']==='approved'&&(!$v['expiry_on']||$v['expiry_on']>=today()),'Blocked batch',409);
                balanceDelta($v['balance_id'],'reserved','-'.$v['qty']);
                change('reservations',$v['id'],['state'=>'issued','released_at'=>now()]);
                moveStock($v['balance_id'],$v['qty'],'out','transfer_out',(string)$v['id'],$links);
            } else {
                $key=['receipt_id'=>$v['receipt_id'],'branch_id'=>$b];
                $balance=one('stock_balances',$key)??['id'=>add('stock_balances',$key+['on_hand'=>0,'reserved'=>0])];
                moveStock($balance['id'],$v['qty'],'in','transfer_in',(string)$v['id'],$links);
            }
        }
        change('transfers',$id,$send?['state'=>'dispatched','dispatched_by'=>$u,'dispatched_at'=>now()]:['state'=>'received','received_by'=>$u,'received_at'=>now()]);
        if($send) alert('warehouse','Transfer dispatched',$t['code'],'SCR-04',$id,$t['destination_id']);
        else replenish($t['product_id']);
        break;
    case 'purchase':
        permit('buy');
        $d=fields('supplier_id:id expected_on:date');
        check($d['expected_on']>=today(),'Expected date is in the past');
        must('suppliers',['id'=>$d['supplier_id'],'active'=>1]);
        $reqs=$input['request_ids']??[];
        check(is_array($reqs)&&array_is_list($reqs)&&count($reqs)<=100);
        $qty='0'; $p=null;
        foreach($reqs as $key){
            check(is_int($key));
            $req=must('purchase_requests',['id'=>$key,'branch_id'=>$b,'state'=>'open']);
            $p??=$req['product_id'];
            check($req['product_id']===$p,'Select requests for one product');
            $qty=bcadd($qty,$req['qty'],3);
            change('purchase_requests',$key,['state'=>'ordered']);
            $alloc[$key]=$req['qty'];
        }
        if(!$reqs){ $p=val('product_id','id'); $qty=(string)val('qty','qty'); }
        product($p,$qty);
        $id=add('purchase_orders',$d+['code'=>codeFor('PO'),'branch_id'=>$b,'state'=>'open','created_by'=>$u]);
        $line=add('purchase_lines',['po_id'=>$id,'product_id'=>$p,'qty'=>$qty]);
        foreach($alloc??[] as $key=>$amount) add('request_allocations',['request_id'=>$key,'po_line_id'=>$line,'qty'=>$amount]);
        return ['id'=>$id,'po_line_id'=>$line,'qty'=>$qty];
    case 'receive':
        permit('warehouse');
        $d=fields('po_line_id:id qty:qty');
        $line=must('purchase_lines',$d['po_line_id']);
        $line['supplier_id']=must('purchase_orders',['id'=>$line['po_id'],'branch_id'=>$b])['supplier_id'];
        $p=product($line['product_id'],$d['qty']);
        $received=totalQty('receipts',['po_line_id'=>$line['id']]);
        $cmp=bccomp(bcadd($received,(string)$d['qty'],3),$line['qty'],3);
        check($cmp<=0,'Exceeds ordered quantity',409);
        $lot=fields('batch_no:short expiry_on:date?')+['product_id'=>$p['id'],'supplier_id'=>$line['supplier_id']];
        check(!$p['expiry_tracked']||$lot['expiry_on'],'Expiry required');
        $old=one('batches',['product_id'=>$p['id'],'supplier_id'=>$line['supplier_id'],'batch_no'=>$lot['batch_no']]);
        check(!$old||$old['expiry_on']===$lot['expiry_on'],'Batch expiry mismatch');
        $batch=$old['id']??add('batches',$lot);
        $id=add('receipts',$d+['code'=>codeFor('RCV'),'branch_id'=>$b,'batch_id'=>$batch,'received_by'=>$u,'quality_state'=>'hold']);
        $s=add('stock_balances',['receipt_id'=>$id,'branch_id'=>$b,'on_hand'=>0,'reserved'=>0]);
        moveStock($s,(string)$d['qty'],'in','receipt',(string)$id);
        change('purchase_orders',$line['po_id'],['state'=>$cmp===0?'received':'partial']);
        if($cmp===0) foreach(many('request_allocations',['po_line_id'=>$line['id']]) as $a) change('purchase_requests',$a['request_id'],['state'=>'received']);
        alert('inspect','Delivery awaiting inspection',$lot['batch_no'],'SCR-08',$id);
        return ['id'=>$id,'batch_id'=>$batch];
    case 'inspect':
        permit('inspect');
        $lot=must('receipts',['id'=>$id,'branch_id'=>$b,'quality_state'=>'hold']);
        $lot+=must('batches',$lot['batch_id']);
        $d=fields('packaging_ok:bool specifications_ok:bool functionality_ok:bool result:short rejection_reason:long?');
        $d['expiry_ok']=(int)(!$lot['expiry_on']||$lot['expiry_on']>gmdate('Y-m-d',strtotime(today().' +30 days')));
        $pass=$d['result']==='approved';
        check($pass?($d['packaging_ok']&&$d['specifications_ok']&&$d['functionality_ok']&&$d['expiry_ok']):($d['result']==='rejected'&&$d['rejection_reason']),'Checklist failed or rejection reason missing');
        $inspection=add('inspections',$d+['receipt_id'=>$id,'inspector_id'=>$u]);
        change('receipts',$id,['quality_state'=>$d['result']]);
        if($pass) replenish($lot['product_id']);
        else {
            add('supplier_returns',['receipt_id'=>$id,'inspection_id'=>$inspection,'qty'=>$lot['qty'],'state'=>'pending']);
            add('nonconformances',['code'=>codeFor('NC'),'inspection_id'=>$inspection,'details'=>$d['rejection_reason'],'state'=>'open','created_by'=>$u]);
        }
        break;
    case 'return':
        permit('warehouse');
        $r=must('supplier_returns',['id'=>$id,'state'=>'pending']);
        $r['balance']=must('stock_balances',['receipt_id'=>$r['receipt_id'],'branch_id'=>$b])['id'];
        moveStock($r['balance'],$r['qty'],'out','return',(string)$id,['return_id'=>$id]);
        change('supplier_returns',$id,['state'=>'returned','returned_at'=>now(),'handled_by'=>$u]);
        change('receipts',$r['receipt_id'],['quality_state'=>'returned']);
        break;
    default: return serviceAction($action,$id);
    }
    return ['id'=>$id];
}
