<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli' && !defined('AIES_SCHEDULED_REQUEST')) exit;
require __DIR__.'/../config/database.php';
require __DIR__.'/../app/core.php';
require __DIR__.'/../app/operations.php';
$db=connect();
$resource='scheduled';
$db->beginTransaction();
removeDocs('request_limits',['expires_at'=>['$lt'=>now()]]);
modify('user_sessions',['expires_at'=>['$lte'=>now()],'ended_at'=>null],['ended_at'=>now()]);
$db->commit();
foreach(many('branches',['active'=>1]) as $branch){
    $scope=$branch['id'];
    $zone=$branch['timezone_name'];
    $day=today();
    $db->beginTransaction();
    try {
        foreach(many('assets',['active'=>1,'branch_id'=>$scope,'next_due_on'=>['$lte'=>gmdate('Y-m-d',strtotime($day.' +7 days'))]]) as $asset){
            if(one('work_orders',['asset_id'=>$asset['id'],'due_on'=>$asset['next_due_on']])) continue;
            $id=add('work_orders',['code'=>codeFor('WO'),'state'=>'open','asset_id'=>$asset['id'],'due_on'=>$asset['next_due_on']]);
            alert('maintain','Maintenance due',$asset['code'],'SCR-09',$id);
            audit('WORK_ORDER_OPENED',$id);
        }
        foreach(stockRows($scope) as $lot){
            if($lot['quality_state']!=='approved'||!$lot['expiry_on']||$lot['on_hand']<=0||$lot['expiry_on']>gmdate('Y-m-d',strtotime($day.' +30 days'))) continue;
            $title=$lot['expiry_on']<$day?'Expired stock':'Near expiry';
            if(!one('notifications',['screen'=>'SCR-08','branch_id'=>$scope,'title'=>$title,'record_key'=>(string)$lot['batch_id']]))
                alert('warehouse',$title,$lot['batch_no'],'SCR-08',$lot['batch_id']);
        }
        foreach(many('stock_policies',['branch_id'=>$scope]) as $row) reorder($row['product_id']);
        $db->commit();
    } catch(Throwable $e){
        $db->rollBack();
        throw $e;
    }
}
echo "Scheduled checks complete\n";
