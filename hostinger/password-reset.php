<?php
declare(strict_types=1);
if(!defined('SENSHI_RESET')){http_response_code(404);exit;}

function sendPasswordResetEmail(array $mail,string $token): void {
  $from=$mail['from'];
  $recipient=$mail['recipient'];
  $url='https://spsportdatasolution.org/clubs/senshi_goju-ryu/reset-password.html#'.$token;
  $message="From: Senshi Goju-Ryu <".$from.">\r\n".
    "To: <".$recipient.">\r\n".
    "Date: ".gmdate(DATE_RFC2822)."\r\n".
    "Subject: Reset your Senshi Goju-Ryu website admin password\r\n".
    "Content-Type: text/plain; charset=UTF-8\r\n\r\n".
    "Open this link to set a new website admin password. It expires in 30 minutes.\r\n\r\n".
    $url."\r\n\r\nIgnore this email if you did not request a reset.\r\n";
  $scheme=$mail['tls']==='implicit'?'smtps':'smtp';
  $smtp=curl_init($scheme.'://'.$mail['host'].':'.$mail['port']);
  $offset=0;
  curl_setopt_array($smtp,[
    CURLOPT_USERNAME=>$mail['username'],
    CURLOPT_PASSWORD=>$mail['password'],
    CURLOPT_USE_SSL=>CURLUSESSL_ALL,
    CURLOPT_SSL_VERIFYPEER=>true,
    CURLOPT_SSL_VERIFYHOST=>2,
    CURLOPT_MAIL_FROM=>'<'.$from.'>',
    CURLOPT_MAIL_RCPT=>['<'.$recipient.'>'],
    CURLOPT_UPLOAD=>true,
    CURLOPT_CONNECTTIMEOUT=>5,
    CURLOPT_TIMEOUT=>15,
    CURLOPT_RETURNTRANSFER=>true,
    CURLOPT_READFUNCTION=>static function($handle,$stream,int $length) use ($message,&$offset): string {
      $chunk=substr($message,$offset,$length);
      $offset+=strlen($chunk);
      return $chunk;
    }
  ]);
  if(curl_exec($smtp)===false)throw new RuntimeException('SMTP delivery failed ('.curl_errno($smtp).')');
}

function handlePasswordReset(PDO $db,string $storage,string $hash,string $action): never {
  $db->exec('CREATE TABLE IF NOT EXISTS admin_password_reset (
    id INTEGER PRIMARY KEY CHECK (id=1), token_hash TEXT NOT NULL,
    credential_hash TEXT NOT NULL, expires INTEGER NOT NULL, retry_after INTEGER NOT NULL)');
  $now=time();
  if($action==='request_password_reset'){
    $configPath=$storage.'/reset-mail.php';
    $mail=is_readable($configPath)?require $configPath:[];
    $port=(int)($mail['port']??0);
    $tls=strtolower((string)($mail['tls']??''));
    if($tls==='ssl')$tls='implicit';
    if(!is_array($mail)||!filter_var($mail['recipient']??'',FILTER_VALIDATE_EMAIL)||
      !filter_var($mail['from']??'',FILTER_VALIDATE_EMAIL)||
      !preg_match('/\A[a-z0-9.-]+\z/i',(string)($mail['host']??''))||
      !in_array($port,[465,587],true)||
      !in_array($tls,['implicit','starttls'],true)||
      empty($mail['username'])||empty($mail['password'])||!extension_loaded('curl')){
      reply(['error'=>'Email recovery is currently unavailable.'],503);
    }
    $mail['port']=$port;
    $mail['tls']=$tls;
    $generic=['success'=>true];
    $email=$_POST['email']??null;
    if(!is_string($email)||strlen($email)>254||strcasecmp(trim($email),$mail['recipient'])!==0)reply($generic);
    $token=bin2hex(random_bytes(32));
    $digest=hash('sha256',$token);
    $q=$db->prepare('INSERT INTO admin_password_reset VALUES(1,?,?,?,?)
      ON CONFLICT(id) DO UPDATE SET token_hash=excluded.token_hash,
      credential_hash=excluded.credential_hash,expires=excluded.expires,retry_after=excluded.retry_after
      WHERE admin_password_reset.retry_after<=?');
    $q->execute([$digest,hash('sha256',$hash),$now+1800,$now+300,$now]);
    if($q->rowCount()===0)reply($generic);
    session_write_close();
    try {
      sendPasswordResetEmail($mail,$token);
    } catch (Throwable $error) {
      $db->prepare("UPDATE admin_password_reset SET token_hash='', expires=0 WHERE token_hash=?")->execute([$digest]);
      error_log('Senshi reset email delivery failed');
      reply(['error'=>'Email delivery is currently unavailable. Try again in five minutes.'],503);
    }
    logAudit($db,'password_reset_requested','auth','admin');
    reply($generic);
  }

  $token=$_POST['token']??null;
  $password=$_POST['password']??null;
  if(!is_string($token)||!preg_match('/\A[a-f0-9]{64}\z/',$token))reply(['error'=>'This reset link is invalid or expired.'],400);
  if(!is_string($password)||strlen($password)<14||strlen($password)>72||str_contains($password,"\0")){
    reply(['error'=>'Choose a password of 14 to 72 bytes.'],400);
  }
  $digest=hash('sha256',$token);
  $credential=hash('sha256',$hash);
  $lookup=$db->prepare('SELECT 1 FROM admin_password_reset WHERE token_hash=? AND credential_hash=? AND expires>?');
  $lookup->execute([$digest,$credential,$now]);
  $valid=$lookup->fetchColumn();
  $lookup->closeCursor();
  if(!$valid)reply(['error'=>'This reset link is invalid or expired.'],400);
  $replacement=password_hash($password,PASSWORD_DEFAULT);
  $db->beginTransaction();
  try {
    $consume=$db->prepare("UPDATE admin_password_reset SET token_hash='',expires=0
      WHERE token_hash=? AND credential_hash=? AND expires>?");
    $consume->execute([$digest,$credential,time()]);
    $replace=$db->prepare("UPDATE settings SET value=? WHERE key='password' AND value=?");
    if($consume->rowCount()!==1){
      $db->rollBack();
      reply(['error'=>'This reset link is invalid or expired.'],400);
    }
    $replace->execute([$replacement,$hash]);
    if($replace->rowCount()!==1){
      $db->rollBack();
      reply(['error'=>'This reset link is invalid or expired.'],400);
    }
    $db->commit();
  } catch (Throwable $error) {
    if($db->inTransaction())$db->rollBack();
    throw $error;
  }
  logAudit($db,'password_reset_completed','auth','admin');
  $_SESSION=[];
  session_destroy();
  reply(['success'=>true]);
}
