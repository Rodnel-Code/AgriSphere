<?php
if(PHP_SAPI!=='cli') exit;
require __DIR__.'/../config/database.php';
require __DIR__.'/../app/core.php';
$db=connect();
$db->beginTransaction();
check(!one('users'),'Bootstrap only works before registration');
$input=['password'=>setting('ADMIN_PASSWORD'),'work_email'=>setting('ADMIN_EMAIL')];
$b=add('branches',['code'=>'HQ','name'=>'Head Office','timezone_name'=>'Asia/Singapore','active'=>1]);
$e=add('employees',['employee_no'=>'HQ-ADMIN','full_name'=>'System Administrator','branch_id'=>$b,'active'=>1]);
add('users',['employee_id'=>$e,'username'=>'admin','work_email'=>val('work_email','email'),'role_id'=>must('roles',['code'=>'admin'])['id'],'branch_id'=>$b,'state'=>'active','password_hash'=>policyPassword(val('password','password'))]);
$db->commit();
echo "Created HQ and initial admin\n";
