<?php
declare(strict_types=1);
function account(array $filter): ?array {
    $u=one('users',$filter,['collation'=>['locale'=>'en','strength'=>2]]);
    if(!$u||!one('branches',['id'=>$u['branch_id'],'active'=>1])) return null;
    $emp=one('employees',['id'=>$u['employee_id'],'active'=>1]);
    if(!$emp) return null;
    return $u+['role'=>must('roles',$u['role_id'])['code'],'employee_no'=>$emp['employee_no'],'full_name'=>$emp['full_name']];
}
function startAccess(int $account,string $level): array {
    global $cookieToken;
    $cookieToken=bin2hex(random_bytes(32));
    add('user_sessions',['user_id'=>$account,'scope'=>$level,'token_digest'=>hash('sha256',$cookieToken),
        'last_activity'=>now(),'expires_at'=>gmdate('Y-m-d H:i:s',time()+($level==='reset'?600:1800))]);
    return ['scope'=>$level];
}
function authenticate(): void {
    global $user,$permissions,$method,$resource,$scope,$zone,$session;
    $token=$_COOKIE['aies_session']??'';
    check(is_string($token)&&strlen($token)===64,'Login required',401);
    $session=one('user_sessions',['token_digest'=>hash('sha256',$token),'ended_at'=>null,'expires_at'=>['$gt'=>now()]]);
    check($session,'Session expired',401);
    $user=account(['id'=>$session['user_id'],'state'=>'active']);
    check($user,'Inactive account',401);
    $level=$session['scope'];
    check($level==='full'||($method==='GET'&&$resource==='session')||($method==='POST'&&($resource==='logout'||in_array($resource,match($level){
        'setup'=>['codes','ack'],'temporary','reset'=>['password'],default=>[]
    },true))),'Restricted session',403);
    if($level!=='reset') change('user_sessions',$session['id'],['last_activity'=>now(),'expires_at'=>gmdate('Y-m-d H:i:s',time()+1800)]);
    $ids=array_column(many('role_permissions',['role_id'=>$user['role_id']]),'permission_id');
    $permissions=array_column(many('permissions',['id'=>['$in'=>$ids]]),'code');
    $scope=filter_var($_GET['branch']??$user['branch_id'],FILTER_VALIDATE_INT);
    check($scope>0,'Invalid branch');
    if($scope!==$user['branch_id']&&!can('overview')){
        $grant=one('branch_grants',['user_id'=>uid(),'branch_id'=>$scope]);
        check($grant && ($method==='GET'||$grant['access_level']==='work'),'Branch denied',403);
    }
    $zone=must('branches',['id'=>$scope,'active'=>1])['timezone_name'];
}
function endAccess(int $account): void {
    modify('user_sessions',['user_id'=>$account,'ended_at'=>null],['ended_at'=>now()]);
}
function secretDigest(string $value): string {
    $key=setting('KEY');
    check(strlen($key)>=32,'Recovery configuration missing',503);
    return hash_hmac('sha256',$value,$key);
}
function failure(): array {
    audit('AUTH_FAILURE',null,'denied');
    http_response_code(401);
    return ['error'=>'Invalid credentials or unavailable account'];
}
function newAccount(bool $admin): array {
    $data=fields('username:username work_email:email role_id:id branch_id:id');
    $data['work_email']=strtolower($data['work_email']);
    $empNo=val('employee_no','short');
    $role=must('roles',$data['role_id']);
    check($admin||!$role['privileged'],'Role unavailable',403);
    must('branches',['id'=>$data['branch_id'],'active'=>1]);
    if($admin){
        $emp=one('employees',['employee_no'=>$empNo,'branch_id'=>$data['branch_id'],'active'=>1]);
        check($emp,'Check the employee ID and branch. An administrator must register the employee first.');
        $pass=bin2hex(random_bytes(15));
        $id=add('users',$data+['employee_id'=>$emp['id'],'password_hash'=>null,'state'=>'active']);
        add('credentials',['kind'=>'temporary','user_id'=>$id,'issued_by'=>uid(),'secret_hash'=>policyPassword($pass),'expires_at'=>gmdate('Y-m-d H:i:s',time()+86400)]);
        return accountMail($id,$pass);
    }
    $pass=val('password','password');
    check($pass===val('confirm','password'),'Passwords differ');
    $ci=['collation'=>['locale'=>'en','strength'=>2]];
    check(!one('users',['username'=>$data['username']],$ci) && !one('registrations',['username'=>$data['username'],'state'=>'pending'],$ci),'Username unavailable',409);
    check(!one('users',['work_email'=>$data['work_email']],$ci),'That Gmail address is already registered',409);
    check(!one('registrations',['work_email'=>$data['work_email'],'state'=>'pending'],$ci),'A pending request already exists for that Gmail address',409);
    $id=add('registrations',[
        'user_id'=>null,'submitted_name'=>val('full_name'),'employee_no'=>$empNo,
        'username'=>$data['username'],'work_email'=>$data['work_email'],'password_hash'=>policyPassword($pass),
        'requested_branch_id'=>$data['branch_id'],'requested_role_id'=>$data['role_id'],'state'=>'pending'
    ]);
    return ['id'=>$id,'state'=>'pending'];
}
function publicAuth(string $action): array {
    global $user,$scope;
    $bucket=hash('sha256',$action.'|'.($_SERVER['REMOTE_ADDR']??'local'));
    $rate=one('request_limits',['bucket'=>$bucket]);
    $hits=(!$rate||$rate['expires_at']<=now())?1:$rate['hits']+1;
    $values=['hits'=>$hits,'expires_at'=>$hits===1?gmdate('Y-m-d H:i:s',time()+600):$rate['expires_at']];
    if($rate) change('request_limits',$rate['id'],$values);
    else add('request_limits',['bucket'=>$bucket]+$values);
    check($hits<=($action==='login'?60:15),'Try again later',429);
    if($action==='register'){
        $r=newAccount(false);
        audit('REGISTRATION_SUBMITTED',$r['id']);
        return $r;
    }
    if($action==='help'){
        $data=fields('submitted_name employee_no:short branch_id:id role_id:id registered_email:email? contact_email:email');
        check(str_ends_with(strtolower($data['contact_email']),'@gmail.com'),'Gmail required');
        $employee=one('employees',['employee_no'=>$data['employee_no']]);
        $match=$employee?account(['employee_id'=>$employee['id'],'branch_id'=>$data['branch_id'],'role_id'=>$data['role_id']]):null;
        $id=add('reset_requests',$data+['user_id'=>$match['id']??null,'state'=>'pending','id_checked'=>0,'identity_verified'=>0]);
        audit('ASSISTED_RESET_REQUESTED',$id);
        return ['submitted'=>true];
    }
    $name=val('identifier');
    $user=account(['$or'=>[['username'=>$name],['work_email'=>$name]]]);
    $scope=$user['branch_id']??null;
    if($user && $user['state']==='locked' && $user['locked_until'] && $user['locked_until']<=now()){
        change('users',uid(),['state'=>'active','failed_attempts'=>0,'locked_until'=>null]);
        $user['state']='active';
        $user['failed_attempts']=0;
    }
    $active=$user && $user['state']==='active';
    if($action==='forgot'){
        if($active){
            $pin=sprintf('%06d',random_int(0,999999));
            modify('credentials',['user_id'=>uid(),'kind'=>'email','revoked_at'=>null],['revoked_at'=>now()]);
            $cid=add('credentials',['user_id'=>uid(),'kind'=>'email','secret_hash'=>secretDigest($pin),'expires_at'=>gmdate('Y-m-d H:i:s',time()+600)]);
            $GLOBALS['pendingMail']=['id'=>uid(),'kind'=>'RESET','to'=>$user['work_email'],
                'subject'=>'AIES password reset','body'=>"Your verification code is $pin. It expires in 10 minutes."];
        }
        return ['message'=>'If eligible, check your registered email'];
    }
    if(!$active) return failure();
    if($action==='login'){
        $pass=val('password','password');
        $temp=one('credentials',['user_id'=>uid(),'kind'=>'temporary','expires_at'=>['$gt'=>now()],'consumed_at'=>null,'revoked_at'=>null]);
        if(!password_verify($pass,$temp['secret_hash']??$user['password_hash']??'')){
            $n=$user['failed_attempts']+1;
            change('users',uid(),['failed_attempts'=>$n]+($n>=5?['state'=>'locked','locked_until'=>gmdate('Y-m-d H:i:s',time()+900)]:[]));
            if($n>=5) endAccess(uid());
            return failure();
        }
        if($temp) change('credentials',$temp['id'],['consumed_at'=>now()]);
        if(!$user['codes_saved_at']) endAccess(uid());
        change('users',uid(),['failed_attempts'=>0,'last_login_at'=>now()]);
        audit('LOGIN_SUCCESS',uid());
        return startAccess(uid(),$temp?'temporary':($user['codes_saved_at']?'full':'setup'));
    }
    $kind=$action==='verify'?'email':'recovery';
    $code=val('code','short');
    if($kind==='recovery') $code=strtoupper(str_replace('-','',$code));
    foreach(many('credentials',['user_id'=>uid(),'kind'=>$kind,'consumed_at'=>null,'revoked_at'=>null,'$or'=>[['expires_at'=>null],['expires_at'=>['$gt'=>now()]]],'attempts'=>['$lt'=>5]]) as $row){
        if(hash_equals($row['secret_hash'],secretDigest($code))){
            change('credentials',$row['id'],['consumed_at'=>now()]);
            audit('RECOVERY_VERIFIED',uid());
            return startAccess(uid(),'reset');
        }
        if($kind==='email') change('credentials',$row['id'],['attempts'=>$row['attempts']+1]);
    }
    return failure();
}
function accountAction(string $action,int $id): array {
    global $user,$session,$cookieToken;
    audit(strtoupper($action),$id?:uid());
    if($action==='logout'){
        change('user_sessions',$session['id'],['ended_at'=>now()]);
        $cookieToken='';
        return ['signed_out'=>true];
    }
    if($action==='password'){
        $hash=$user['password_hash'];
        if($session['scope']==='temporary'){
            $hash=must('credentials',['user_id'=>uid(),'kind'=>'temporary','consumed_at'=>['$ne'=>null]],['sort'=>['id'=>-1]])['secret_hash'];
        }
        if($session['scope']!=='reset') check(password_verify(val('current','password'),$hash??''),'Incorrect current password',403);
        $pass=val('password','password');
        check($pass===val('confirm','password')&&!password_verify($pass,$hash??''),'Confirm a different password');
        change('users',uid(),['password_hash'=>policyPassword($pass),'failed_attempts'=>0]);
        modify('credentials',['user_id'=>uid(),'kind'=>['$ne'=>'recovery'],'revoked_at'=>null],['revoked_at'=>now()]);
        endAccess(uid());
        $cookieToken='';
        return ['signed_out'=>true];
    }
    if(in_array($action,['codes','ack'],true)){
        check($session['scope']==='setup'&&!$user['codes_saved_at'],'Already configured',409);
        if($action==='codes'){
            modify('credentials',['user_id'=>uid(),'kind'=>'recovery','revoked_at'=>null],['revoked_at'=>now()]);
            $codes=[];
            for($i=0;$i<5;$i++){
                $code=strtoupper(bin2hex(random_bytes(8)));
                add('credentials',['user_id'=>uid(),'kind'=>'recovery','secret_hash'=>secretDigest($code)]);
                $codes[]=implode('-',str_split($code,4));
            }
            return ['codes'=>$codes];
        }
        check(val('saved','bool')&&count(many('credentials',['user_id'=>uid(),'kind'=>'recovery','revoked_at'=>null,'consumed_at'=>null]))===5,'Save codes first');
        change('users',uid(),['codes_saved_at'=>now()]);
        endAccess(uid());
        return startAccess(uid(),'full');
    }
    permit('admin');
    if($action==='create_user') return newAccount(true);
    if($action==='approve'||$action==='reject'){
        $reg=must('registrations',$id);
        check($reg['state']==='pending','Already reviewed',409);
        $reason=val('reason','long',true);
        if($action==='reject'){
            change('registrations',$id,['state'=>'rejected','decided_by'=>uid(),'decided_at'=>now(),'reason'=>$reason]);
            return ['id'=>$id,'state'=>'rejected'];
        }
        if($reg['user_id']!==null){
            $existing=must('users',$reg['user_id']);
            check($existing['state']==='pending','Already reviewed',409);
            change('users',$reg['user_id'],['state'=>'active']);
            change('registrations',$id,['state'=>'active','decided_by'=>uid(),'decided_at'=>now(),'reason'=>$reason]);
            return accountMail($reg['user_id'],null);
        }
        $emp=one('employees',['employee_no'=>$reg['employee_no']??'','branch_id'=>$reg['requested_branch_id'],'active'=>1]);
        check($emp,'Check the employee ID and branch. An administrator must register the employee first.');
        check(is_string($reg['password_hash']??null) && $reg['password_hash']!=='','Registration password missing',409);
        $email=strtolower((string)$reg['work_email']);
        $ci=['collation'=>['locale'=>'en','strength'=>2]];
        check(!one('users',['username'=>$reg['username']],$ci),'Username unavailable',409);
        check(!one('users',['work_email'=>$email],$ci),'That Gmail address is already registered',409);
        $userId=add('users',[
            'employee_id'=>$emp['id'],'username'=>$reg['username'],'work_email'=>$email,
            'role_id'=>$reg['requested_role_id'],'branch_id'=>$reg['requested_branch_id'],
            'password_hash'=>$reg['password_hash'],'state'=>'active'
        ]);
        change('registrations',$id,['user_id'=>$userId,'state'=>'active','decided_by'=>uid(),'decided_at'=>now(),'reason'=>$reason]);
        return accountMail($userId,null);
    }
    $target=account(['id'=>$id]);
    check($target,'User unavailable',404);
    if($action==='resend_account'){
        check($target['state']==='active','Active user required',409);
        if($target['password_hash']!==null){
            must('registrations',['user_id'=>$id,'state'=>'active']);
            return accountMail($id,null);
        }
        $previous=must('credentials',['user_id'=>$id,'kind'=>'temporary','revoked_at'=>null,'consumed_at'=>null,'request_id'=>null]);
        check($previous['issued_by']!==null,'Use assisted recovery',409);
        change('credentials',$previous['id'],['revoked_at'=>now()]);
        $pass=bin2hex(random_bytes(15));
        add('credentials',['user_id'=>$id,'kind'=>'temporary','secret_hash'=>policyPassword($pass),
            'issued_by'=>uid(),'expires_at'=>gmdate('Y-m-d H:i:s',time()+86400)]);
        return accountMail($id,$pass);
    }
    $data=[];
    if($action==='unlock'){
        check($target['state']==='locked','Account is not locked',409);
        $data=['state'=>'active','failed_attempts'=>0,'locked_until'=>null];
    } elseif($action==='temporary'){
        check($target['state']==='active' && val('id_checked','bool') && val('identity_verified','bool'),'Verify identity first');
        $req=val('request_id','id');
        must('reset_requests',['id'=>$req,'user_id'=>$id,'state'=>'pending']);
        change('reset_requests',$req,['state'=>'issued','reviewed_by'=>uid(),'reviewed_at'=>now(),'id_checked'=>1,'identity_verified'=>1]);
        $pass=bin2hex(random_bytes(15));
        modify('credentials',['user_id'=>$id,'revoked_at'=>null],['revoked_at'=>now()]);
        add('credentials',['user_id'=>$id,'kind'=>'temporary','secret_hash'=>policyPassword($pass),'issued_by'=>uid(),'request_id'=>$req,'expires_at'=>gmdate('Y-m-d H:i:s',time()+86400)]);
        $data=['password_hash'=>null,'codes_saved_at'=>null];
    } else {
        check($target['state']==='active','Active user required',409);
        if($target['role']==='admin') check(count(many('users',['role_id'=>$target['role_id'],'state'=>'active']))>1,'Last administrator protected',409);
        $data=$action==='role'?fields('role_id:id branch_id:id'):['state'=>'deactivated'];
        if($action==='role'){
            must('branches',['id'=>$data['branch_id'],'active'=>1]);
            change('employees',$target['employee_id'],['branch_id'=>$data['branch_id']]);
        }
        removeDocs('branch_grants',['user_id'=>$id]);
    }
    change('users',$id,$data);
    endAccess($id);
    return ['id'=>$id]+(isset($pass)?['temporary_password'=>$pass]:[]);
}
