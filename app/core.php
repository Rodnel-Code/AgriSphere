<?php
declare(strict_types=1);
class ApiError extends RuntimeException {}
function check($ok,string $message='Invalid input',int $status=422): void {
    if (!$ok) throw new ApiError($message,$status);
}
function val(string $k,string $type='text',bool $optional=false): mixed {
    global $input;
    $v=$input[$k]??null;
    if ($optional && ($v===null || $v==='')) return null;
    if(is_string($v) && $type!=='password') $v=trim($v);
    $valid=match($type){
        'id'=>is_int($v) && $v>0,
        'int'=>is_int($v) && $v>=0 && $v<=1000000,
        'bool'=>is_bool($v),
        'qty','amount'=>(is_string($v)||is_int($v)) && preg_match('/^\d{1,12}(\.\d{1,3})?$/D',(string)$v) && ($type==='amount'||$v>0),
        'email'=>is_string($v) && strlen($v)<=254 && filter_var($v,FILTER_VALIDATE_EMAIL),
        'date','time'=>is_string($v) && validDate($v,$type==='date'?'Y-m-d':'Y-m-d H:i:s'),
        'zone'=>is_string($v) && in_array($v,timezone_identifiers_list(),true),
        'username'=>is_string($v) && preg_match('/^[^\s@]{4,30}$/uD',$v),
        default=>is_string($v) && $v!=='' && !str_contains($v,chr(0)) && mb_strlen($v)<=(['short'=>48,'long'=>10000,'password'=>512][$type]??255)
    };
    check($valid,"Invalid or missing $k");
    return is_bool($v)?(int)$v:$v;
}
function validDate($v,$fmt): bool {
    if(str_contains($v,chr(0))) return false;
    $date=DateTimeImmutable::createFromFormat('!'.$fmt,$v);
    return $date && $date->format($fmt)===$v && (int)$date->format('Y')>=1000;
}
function fields(string $spec,bool $partial=false): array {
    global $input;
    $data=[];
    foreach(explode(' ',$spec) as $field){
        [$key,$type]=array_pad(explode(':',rtrim($field,'?')),2,'text');
        if(!$partial || array_key_exists($key,$input)) $data[$key]=val($key,$type,str_ends_with($field,'?'));
    }
    check($data,'No writable fields');
    return $data;
}
function now(): string {return gmdate('Y-m-d H:i:s');}
function codeFor(string $prefix): string {return $prefix.'-'.strtoupper(bin2hex(random_bytes(8)));}
function can(string $any): bool {
    global $permissions;
    return (bool)array_intersect(explode(' ',$any),$permissions);
}
function permit(string $any): void {check(can($any),'Forbidden',403);}
function uid(): int {global $user;return $user['id'];}
function branch(): int {global $scope;return $scope;}
function today(): string {global $zone;return (new DateTimeImmutable('now',new DateTimeZone($zone)))->format('Y-m-d');}
function audit(string $event,$record=null,string $outcome='success'): void {
    global $user,$scope,$resource;
    add('audit_events',['actor_id'=>$user['id']??null,'actor_label'=>$user['username']??'anonymous',
        'role_label'=>$user['role']??null,'branch_id'=>$scope??null,'action_code'=>$event,
        'screen'=>$resource,'entity_type'=>$resource,'record_key'=>$record,'outcome'=>$outcome]);
}
function alert(string $permission,string $title,string $message,string $screen,int $key,?int $location=null): void {
    $b=$location??branch();
    $p=must('permissions',['code'=>$permission]);
    $roles=array_column(many('role_permissions',['permission_id'=>$p['id']]),'role_id');
    foreach(many('users',['role_id'=>['$in'=>$roles],'state'=>'active']) as $recipient){
        if($recipient['branch_id']===$b||$permission==='admin')
            add('notifications',compact('title','message','screen')+['user_id'=>$recipient['id'],'branch_id'=>$b,'record_key'=>(string)$key]);
    }
}
function policyPassword(string $pass): string {
    check(mb_strlen(trim($pass))>=15 && !preg_match('/^(.)\1+$/uD',$pass)
        && !in_array(strtolower($pass),['password123456789','123456789012345','qwertyuiopasdfgh','agrisphere12345'],true),'Choose a less common passphrase of at least 15 characters');
    return password_hash($pass,PASSWORD_ARGON2ID);
}
