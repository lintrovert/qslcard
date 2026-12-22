<?php
declare(strict_types=1);

require_once __DIR__.'/cli-process.php';

function recovery_cli_binary(): ?string
{
    return qsl_cli_binary();
}

function recovery_dispatch_start(): string
{
    if((app_config()['app']['recovery_delivery']??'auto')==='manual')return 'manual';
    $script=dirname(__DIR__).'/cli/recovery-mail.php';
    if(qsl_cli_binary()&&function_exists('proc_open')&&is_file($script)){
        $ticketPath=null;
        try {
            $ticket=bin2hex(random_bytes(16));$ticketPath=dirname(__DIR__).'/.recovery-start-'.$ticket.'.php';
            $file=@fopen($ticketPath,'x');if(!$file)throw new RuntimeException('RECOVERY_LAUNCH_NOT_WRITABLE');
            fwrite($file,'<?php exit; ?>');fclose($file);@chmod($ticketPath,0600);
            if(qsl_cli_spawn($script,['--drain='.$ticket])){
                $until=microtime(true)+3;
                do {if(@file_get_contents($ticketPath)==='<?php exit; ?>ready')return 'process';usleep(25000);}while(microtime(true)<$until);
            }
        }catch(Throwable $error){error_log('Recovery automatic launch failed: '.get_class($error));}
        finally{if($ticketPath!==null&&is_file($ticketPath))@unlink($ticketPath);}
    }
    $lock=dirname(__DIR__).'/.recovery-worker.php';
    $writable=is_file($lock)?is_writable($lock):is_writable(dirname(__DIR__));
    return function_exists('fastcgi_finish_request')&&$writable?'fpm':'unavailable';
}

function recovery_auto_drain(int $maxSeconds=900): array
{
    require_once __DIR__.'/password-recovery.php';
    require_once __DIR__.'/mailer.php';
    ignore_user_abort(true);@set_time_limit(0);
    $path=dirname(__DIR__).'/.recovery-worker.php';
    if(is_link($path))throw new RuntimeException('RECOVERY_WORKER_LOCK_INVALID');
    $handle=@fopen($path,'c+');if(!$handle)throw new RuntimeException('RECOVERY_WORKER_LOCK_UNAVAILABLE');@chmod($path,0600);
    $total=['sent'=>0,'failed'=>0,'discarded'=>0,'busy'=>false];
    if(!flock($handle,LOCK_EX|LOCK_NB)){fclose($handle);$total['busy']=true;return $total;}
    $deadline=microtime(true)+max(1,min(900,$maxSeconds));
    try {
        do {
            $guard=null;$next=null;
            try {
                $guard=$GLOBALS['qsl_operations_lock']??new QslOperationsLock(dirname(__DIR__,2));
                if(empty(app_config()['mail']['enabled']))break;
                $pdo=platform_db();$result=recovery_run_mail($pdo,'send_site_mail',1);
                foreach(['sent','failed','discarded'] as $key)$total[$key]+=$result[$key];
                $next=$pdo->query('SELECT MIN(next_attempt) FROM '.recovery_root_table('qsl_recovery_mail'))->fetchColumn();
                if($next===null||$next===false){
                    flock($handle,LOCK_UN);
                    $next=$pdo->query('SELECT MIN(next_attempt) FROM '.recovery_root_table('qsl_recovery_mail'))->fetchColumn();
                    if($next===null||$next===false||!flock($handle,LOCK_EX|LOCK_NB))break;
                }
            }catch(RuntimeException $error){
                if($error->getMessage()!=='QSL_MAINTENANCE_BUSY')throw $error;
                $next=time()+2;
            }finally{unset($GLOBALS['qsl_operations_lock']);unset($guard);}
            $wait=max(0,min(2,(int)$next-time()));if($wait)usleep($wait*1000000);else usleep(100000);
        }while(microtime(true)<$deadline);
        return $total;
    }finally{flock($handle,LOCK_UN);fclose($handle);}
}
