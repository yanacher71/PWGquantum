<?php
declare(strict_types=1);
require_once __DIR__.'/cable-access.php';
pwg_private_headers();
session_name('PWG_CUSTOMER');
session_set_cookie_params(['path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
ini_set('session.use_strict_mode','1');
session_start();
$config=require dirname(__DIR__,2).'/pwg-db-config.php';
$pdo=new PDO('mysql:host='.$config['host'].';dbname='.$config['database'].';charset=utf8mb4',$config['username'],$config['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
function ch($v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function cq(string $sql,array $args=[]):PDOStatement{global $pdo;$s=$pdo->prepare($sql);$s->execute($args);return $s;}
function csrf():string{return $_SESSION['csrf']??=bin2hex(random_bytes(32));}
function check_csrf():void{if(!is_string($_POST['csrf']??null)||!hash_equals(csrf(),$_POST['csrf'])){http_response_code(403);exit('Invalid request');}}
function go(string $path='/customer.php'):never{header('Location: '.$path);exit;}
function limit_attempt(string $action,int $max=10):void{
 $key=hash('sha256',$action.'|'.($_SERVER['REMOTE_ADDR']??'unknown'));
 cq('INSERT INTO customer_rate_limits(bucket,attempts,expires_at) VALUES (?,1,DATE_ADD(NOW(),INTERVAL 15 MINUTE)) ON DUPLICATE KEY UPDATE attempts=IF(expires_at<NOW(),1,attempts+1),expires_at=IF(expires_at<NOW(),DATE_ADD(NOW(),INTERVAL 15 MINUTE),expires_at)',[$key]);
 if((int)cq('SELECT attempts FROM customer_rate_limits WHERE bucket=?',[$key])->fetchColumn()>$max){http_response_code(429);exit('Please try again later.');}
}
function customer_mail(string $to,string $subject,string $body):bool{return mail($to,$subject,$body,'From: info@pwgquantum.com');}
function send_token(int $id,string $email,string $purpose):bool{
 $token=bin2hex(random_bytes(32));
 cq('INSERT INTO customer_auth_tokens(token_hash,customer_id,purpose,expires_at) VALUES (?,?,?,DATE_ADD(NOW(),INTERVAL 1 HOUR))',[hash('sha256',$token),$id,$purpose]);
 return customer_mail($email,'PWG Quantum account '.$purpose,'Open https://pwgquantum.com/customer.php?action='.$purpose.'&token='.$token);
}
function token_record(string $token,string $purpose):array|false{
 if(!preg_match('/^[a-f0-9]{64}$/D',$token))return false;
 return cq('SELECT customer_id FROM customer_auth_tokens WHERE token_hash=? AND purpose=? AND expires_at>NOW()',[hash('sha256',$token),$purpose])->fetch();
}
