<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

// The pending message only lives in memory until the current request commits.
function accountMail(int $id, ?string $password): array {
    global $pendingMail;
    $a=must('users',$id);
    $name=must('employees',$a['employee_id'])['full_name'];
    $role=must('roles',$a['role_id'])['name'];
    $branch=must('branches',$a['branch_id'])['name'];
    $kind=$password===null?'APPROVAL':'INVITATION';
    $subject=$password===null?'Your AgriSphere account is approved':'Your AgriSphere account is ready';
    $instructions=$password===null?'Sign in with the password you chose during registration.':
        "Temporary password: $password\n\nThis password works once and expires in 24 hours. Change it at first sign-in and save your recovery codes.";
    $body="Hello $name,\n\n$subject.\n\nUsername: {$a['username']}\nRole: $role\nBranch: $branch\n$instructions";
    $url=getenv('AIES_LOGIN_URL');
    if($url && filter_var($url,FILTER_VALIDATE_URL) && str_starts_with($url,'https://')) $body.="\n\nSign in: $url";
    $body.="\n\nIf you did not expect this email, contact your administrator.\nAgriSphere Administration";
    $pendingMail=compact('id','kind','subject','body','password')+['to'=>$a['work_email']];
    return ['id'=>$id];
}

function gmailPassword(): string {
    $path=dirname(__DIR__,3).'/private/AgriSphere2/gmail.password';
    return trim(getenv('AIES_GMAIL_APP_PASSWORD') ?: (is_file($path)?file_get_contents($path):''));
}

function sendMessage(string $to,string $subject,#[SensitiveParameter] string $body): string {
    try {
        $local=getenv('AIES_DB')==='aies_test' && getenv('AIES_TEST_MAIL')==='1';
        if(getenv('AIES_DB')==='aies_test'&&!$local) return 'unconfigured';
        if(!$local && !gmailPassword()) return 'unconfigured';
        require_once __DIR__.'/../vendor/autoload.php';
        $mail=new PHPMailer(true);
        $mail->isSMTP();
        $mail->CharSet='UTF-8';
        $mail->Timeout=12;
        $sender=getenv('AIES_GMAIL_USER') ?: 'agrisphere0@gmail.com';
        if($local){
            $mail->Host='127.0.0.1';
            $mail->Port=18025;
            $mail->SMTPAutoTLS=false;
        }else{
            $mail->Host='smtp.gmail.com';
            $mail->Port=587;
            $mail->SMTPSecure=PHPMailer::ENCRYPTION_STARTTLS;
            $mail->SMTPAuth=true;
            $mail->Username=$sender;
            $mail->Password=gmailPassword();
        }
        $mail->setFrom($sender,'AgriSphere Administration');
        $mail->addAddress($to);
        $mail->Subject=$subject;
        $mail->Body=$body;
        return $mail->send()?'accepted':'failed';
    } catch(Throwable) {
        return 'failed';
    }
}

function deliverPending(array $result): array {
    global $pendingMail,$db;
    if(!isset($pendingMail)) return $result;
    $m=$pendingMail;
    $status=sendMessage($m['to'],$m['subject'],$m['body']);
    try {
        $db->beginTransaction();
        audit($m['kind'].'_MAIL_'.strtoupper($status),$m['id'],$status==='accepted'?'success':'failed');
        $db->commit();
    } catch(Throwable){
        if($db->inTransaction()) $db->rollBack();
        error_log('Account mail audit unavailable');
    }
    if($m['kind']==='RESET') return $result;
    $result['mail_status']=$status;
    if($status==='unconfigured' && $m['password']!==null) $result['temporary_password']=$m['password'];
    return $result;
}
