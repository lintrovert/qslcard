<?php
declare(strict_types=1);
// Routing and request hardening on the public/ web root: the dev router (same rules as production nginx) and, when
// available, Apache with public/.htaccess. Only public/ is reachable; clean addresses work; old addresses redirect.
function security_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$root = sys_get_temp_dir().'/qsl-http-security-'.bin2hex(random_bytes(6));
$servers = [];
function security_call(int $port, string $path, ?string $body = null, array $headers = []): array {
    $curl = curl_init('http://127.0.0.1:'.$port.$path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers), CURLOPT_PATH_AS_IS => true]);
    if ($body !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($curl); $status = curl_getinfo($curl, CURLINFO_HTTP_CODE); $length = curl_getinfo($curl, CURLINFO_HEADER_SIZE);curl_close($curl);
    return [$status, substr((string)$raw, $length), substr((string)$raw, 0, $length)];
}
function security_port(): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);fclose($socket);return $port;
}
function security_location(array $response): string { return preg_match('/^Location:\s*(\S+)/mi', $response[2], $m) ? $m[1] : ''; }
try {
    foreach (['backend/lib','public/api','public/vendor/x','tests','docs','database'] as $dir) mkdir($root.'/'.$dir, 0700, true);
    require __DIR__.'/vault-fixture.php';copy_vault_fixture($root);
    foreach (['bootstrap.php','schema.php','http-security.php'] as $name) copy(__DIR__.'/../backend/lib/'.$name, $root.'/backend/lib/'.$name);
    copy(__DIR__.'/../public/api/public.php', $root.'/public/api/public.php');copy(__DIR__.'/../public/api/manifest.php', $root.'/public/api/manifest.php');
    mkdir($root.'/public/assets');copy(__DIR__.'/../public/assets/app-icon-180.png', $root.'/public/assets/app-icon-180.png');
    copy(__DIR__.'/../dev-router.php', $root.'/dev-router.php');copy(__DIR__.'/../public/.htaccess', $root.'/public/.htaccess');
    file_put_contents($root.'/backend/config.php', '<?php return ["app"=>["admin_token"=>""]];');
    file_put_contents($root.'/public/api/cards.php', '<?php require __DIR__."/../../backend/lib/bootstrap.php";handle_cors();require_admin();json_response(["data"=>"authorized"]);');
    file_put_contents($root.'/public/api/auth.php', '<?php if(isset($_SERVER["HTTP_X_TEST_LENGTH"]))$_SERVER["CONTENT_LENGTH"]=$_SERVER["HTTP_X_TEST_LENGTH"]==="empty"?"":$_SERVER["HTTP_X_TEST_LENGTH"];require __DIR__."/../../backend/lib/bootstrap.php";handle_cors();$a=read_json();json_response(["data"=>$a,"same"=>$a===read_json()]);');
    file_put_contents($root.'/public/index.php', '<?php echo "fixture-index";');
    file_put_contents($root.'/public/install.php', '<?php http_response_code(403);echo "fixture-locked";');
    file_put_contents($root.'/public/index.html', '<!doctype html><title>fixture</title>Records page');
    file_put_contents($root.'/public/shipments.html', '<!doctype html><title>fixture</title>Shipments page');
    file_put_contents($root.'/public/app.js', 'window.fixture=true;');
    file_put_contents($root.'/public/vendor/x/lib.css', 'b{}');
    file_put_contents($root.'/public/private.php', '<?php echo "must-not-run";');
    file_put_contents($root.'/public/notes.cjs', 'PRIVATE-FIXTURE');
    file_put_contents($root.'/tests/danger.php', '<?php file_put_contents(__DIR__."/executed","bad");echo "must-not-run";');
    foreach (['docs/private.md','database/schema.sql','server.log','backup.zip','public/config.js.bak','.env','public/.env'] as $name) file_put_contents($root.'/'.$name, 'PRIVATE-FIXTURE');
    $port = security_port();
    $servers[] = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-S', '127.0.0.1:'.$port, '-t', $root, $root.'/dev-router.php'], [['pipe','r'],['file',$root.'/process.log','a'],['file',$root.'/process.log','a']], $pipes, $root);
    for ($i=0;$i<50;$i++) { if (security_call($port, '/shipments')[0]===200) break;usleep(100000); }
    // only public/ is reachable
    $blocked = ['/tests/danger.php','/backend/config.php','/backend/lib/bootstrap.php','/backend/tenant-config/.vault-runtime.php','/docs/private.md','/database/schema.sql',
        '/server.log','/backup.zip','/.env','/.htaccess','/dev-router.php','/private.php','/config.js.bak','/notes.cjs','/api/cards.php/extra','/../docs/private.md',
        '/api/../../docs/private.md','/%74ests/danger.php','/%252eenv','/public/index.html','/public/app.js','/backend/lib/http-security.php','/nope'];
    foreach ($blocked as $path) { $r=security_call($port,$path);security_check(in_array($r[0],[403,404],true),'Dev route exposed: '.$path.' ('.$r[0].')');security_check(!str_contains($r[1],'PRIVATE-FIXTURE')&&!str_contains($r[1],'must-not-run'),'Private content leaked: '.$path); }
    security_check(!file_exists($root.'/tests/executed'),'Test PHP executed through HTTP');
    // clean addresses and assets
    security_check(security_call($port,'/')[1]==='fixture-index','"/" does not run index.php');
    $page=security_call($port,'/shipments');security_check($page[0]===200&&str_contains($page[1],'Shipments page'),'Clean page address not served');
    security_check(security_call($port,'/index')[0]===404,'"/index" duplicates the root page');
    security_check(security_call($port,'/app.js')[0]===200&&security_call($port,'/vendor/x/lib.css')[0]===200,'Assets not served from public/');
    // old addresses
    foreach (['/shipments.html'=>'/shipments','/frontend/shipments.html?x=1'=>'/shipments?x=1','/frontend/index.html'=>'/','/index.html'=>'/','/frontend/confirm.html?token=abc'=>'/confirm?token=abc','/frontend/app.js'=>'/app.js'] as $old=>$new) {
        $r=security_call($port,$old);security_check($r[0]===301&&str_ends_with(security_location($r),$new),'Old address not redirected: '.$old.' -> '.security_location($r));
    }
    security_check(security_call($port,'/backend/api/cards.php')[0]===security_call($port,'/api/cards.php')[0],'Old API address does not answer like the new one');
    // the web app manifest: public name and icons only, no sign-in needed
    $manifest=security_call($port,'/api/manifest.php');$app=json_decode($manifest[1],true);
    security_check($manifest[0]===200&&stripos($manifest[2],'Content-Type: application/manifest+json')!==false&&stripos($manifest[2],'Cache-Control: no-cache')!==false,'Manifest not served');
    security_check([$app['start_url'],$app['scope'],$app['display'],$app['short_name'],$app['name']]===['/','/','standalone','QSL','QSL 卡片寄送管理'],'Manifest without a site name');
    foreach($app['icons'] as $icon)security_check(is_file(__DIR__.'/../public'.$icon['src']),'Manifest icon missing: '.$icon['src']);
    file_put_contents($root.'/backend/config.php', '<?php return ["app"=>["admin_token"=>"","site_name"=>"BA1TEST </script>\"QSL"],"db"=>["password"=>"PRIVATE-FIXTURE"]];');
    $named=security_call($port,'/api/manifest.php');security_check(json_decode($named[1],true)['short_name']==='BA1TEST </script>"QSL'&&!str_contains($named[1],'PRIVATE-FIXTURE'),'Manifest does not carry the site name');
    security_check(security_call($port,'/api/manifest.php','{}')[0]===405,'Manifest accepts POST');
    security_check(stripos(security_call($port,'/assets/app-icon-180.png')[2],'Content-Type: image/png')!==false,'Home Screen icon not served');
    file_put_contents($root.'/backend/config.php', '<?php return ["app"=>["admin_token"=>""]];');
    // fail-closed authentication, headers, bounded JSON
    $anonymous=security_call($port,'/api/cards.php');security_check($anonymous[0]===503,'Empty credentials allowed loopback access');
    security_check(security_call($port,'/api/cards.php',null,['X-Forwarded-For: 127.0.0.1','Origin: http://localhost'])[0]===503,'Forwarded/local origin bypass');
    foreach (['X-Content-Type-Options: nosniff','Cache-Control: no-store','X-Frame-Options: DENY','Referrer-Policy: no-referrer'] as $header) security_check(stripos($anonymous[2],$header)!==false,'Missing header '.$header);
    file_put_contents($root.'/backend/config.php', '<?php return ["app"=>["admin_token"=>"security-fixture"]];');
    security_check(security_call($port,'/api/cards.php')[0]===401,'Missing token accepted');
    security_check(security_call($port,'/api/cards.php?token=security-fixture')[0]===401,'Query token accepted');
    security_check(security_call($port,'/api/cards.php',null,['X-Admin-Token: wrong'])[0]===401,'Wrong token accepted');
    security_check(security_call($port,'/api/cards.php',null,['X-Admin-Token: security-fixture'])[0]===200,'Valid static token rejected');
    security_check(security_call($port,'/backend/api/cards.php',null,['X-Admin-Token: security-fixture'])[0]===200,'Old API address rejected a valid token');
    security_check(security_call($port,'/api/auth.php',json_encode(['nested'=>['name'=>'fixture']]))[0]===200,'Valid object rejected');
    security_check(security_call($port,'/api/auth.php',null,['X-Test-Length: empty'])[0]===200,'Empty FastCGI content length rejected');
    security_check(security_call($port,'/api/auth.php',null,['X-Test-Length: 0'])[0]===200,'Zero content length rejected');
    foreach (['-1','invalid','1048577'] as $length) security_check(security_call($port,'/api/auth.php',null,['X-Test-Length: '.$length])[0]===413,'Invalid content length accepted');
    security_check(security_call($port,'/api/auth.php',json_encode(['value'=>str_repeat('x',1048576)]),['X-Test-Length: empty'])[0]===413,'Empty content length bypassed stream limit');
    $repeat=json_decode(security_call($port,'/api/auth.php','{"username":"fixture"}')[1],true);security_check($repeat['same']===true,'Body cannot be read twice');
    foreach (['[]','null','true','"text"','{bad',str_repeat('{"a":',40).'1'.str_repeat('}',40)] as $body) security_check(security_call($port,'/api/auth.php',$body)[0]===400,'Invalid JSON accepted');
    security_check(security_call($port,'/api/auth.php',json_encode(['value'=>str_repeat('x',1048576)]))[0]===413,'Oversized JSON accepted');
    foreach (['','?token[]=a','?token=abc','?token='.str_repeat('a',33),'?token='.str_repeat('a',32).'%0A'] as $query) {
        $r=security_call($port,'/api/public.php'.$query);security_check($r[0]===400,'Malformed public token accepted');security_check(!str_contains($r[1],'Warning')&&!str_contains($r[1],$root),'PHP details leaked');
    }
    $apache = getenv('QSL_TEST_APACHE') ?: 'httpd';
    if (is_file($apache)) {
        $apacheRoot = str_replace('\\','/',dirname(dirname($apache)));$site=str_replace('\\','/',$root.'/public');$apachePort=security_port();
        $conf='ServerRoot "'.$apacheRoot.'"'."\nListen 127.0.0.1:$apachePort\nServerName 127.0.0.1\n";
        foreach (['authz_core','rewrite','headers','mime','dir'] as $module) $conf.="LoadModule {$module}_module modules/mod_$module.so\n";
        $conf.='DocumentRoot "'.$site.'"'."\nErrorLog \"$root/apache-error.log\"\nPidFile \"$root/apache.pid\"\n";
        $conf.="<Directory \"$site\">\nAllowOverride All\nRequire all granted\n</Directory>\n";
        file_put_contents($root.'/apache.conf',$conf);
        $servers[]=proc_open([$apache,'-X','-f',$root.'/apache.conf'],[['pipe','r'],['file',$root.'/apache-process.log','a'],['file',$root.'/apache-process.log','a']],$pipes,$root);
        for($i=0;$i<50;$i++){if(security_call($apachePort,'/shipments')[0]===200)break;usleep(100000);}
        security_check(security_call($apachePort,'/shipments')[0]===200,'Apache rules reject clean page address');
        security_check(security_call($apachePort,'/app.js')[0]===200,'Apache rules reject JS');
        $old=security_call($apachePort,'/frontend/shipments.html?x=1');security_check($old[0]===301&&str_ends_with(security_location($old),'/shipments?x=1'),'Apache does not redirect old addresses');
        foreach(['/private.php','/config.js.bak','/notes.cjs','/.env','/.htaccess','/api/cards.php/extra','/%252eenv'] as $path)security_check(in_array(security_call($apachePort,$path)[0],[400,403,404],true),'Apache exposed '.$path);
        security_check(stripos(security_call($apachePort,'/shipments')[2],'X-Content-Type-Options: nosniff')!==false,'Apache security headers missing');
        echo "PASS: real Apache public/.htaccess: clean page address, assets, old-address redirect, deny rules, headers. PHP handler not part of this isolated Apache fixture.\n";
    } else echo "SKIP: Apache binary unavailable.\n";
    echo "PASS: public/ web root only, clean addresses and old-address redirects, fail-closed authentication including loopback/proxy, headers, bounded JSON, JSON shape/depth, cached body, malformed public tokens. No production database or mail access.\n";
} finally {
    foreach($servers as $server)if(is_resource($server)){proc_terminate($server);proc_close($server);}
    if(is_dir($root)){
        $items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($items as $item){if($item->isDir())rmdir($item->getPathname());else unlink($item->getPathname());}rmdir($root);
    }
}
