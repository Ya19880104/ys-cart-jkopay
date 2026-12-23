<?php
/**
 * Real callback and HMAC client with caller-selected unchanged Core guard.
 * Without --core-guard, exercises no-guard fallback. WP, settings, limiter
 * storage, order lookup and settlement are offline doubles; HTTP is forbidden.
 */
declare(strict_types=1);
namespace {
    define('ABSPATH', __DIR__ . '/');
    $source=dirname(__DIR__,2); $core='';
    foreach(array_slice($argv,1) as $arg) {
        if(str_starts_with($arg,'--source-root=')) $source=substr($arg,14);
        if(str_starts_with($arg,'--core-guard=')) $core=substr($arg,13);
    }
    class WP_Error {
        public function __construct(private string $code,private string $message='',private array $data=[]) {}
        public function get_error_data(): array { return $this->data; }
        public function get_error_code(): string { return $this->code; }
    }
    class WP_REST_Response {
        public function __construct(private mixed $data,private int $status=200) {}
        public function get_status(): int { return $this->status; }
        public function get_data(): mixed { return $this->data; }
    }
    class WP_REST_Request {
        private array $attributes=[];
        public array $params=[];
        public function __construct(private string $body,private array $headers=[]) {}
        public function get_body(): string { return $this->body; }
        public function get_header(string $name): string { return $this->headers[strtolower($name)]??''; }
        public function get_content_type(): array { return ['value'=>trim(explode(';',$this->get_header('content-type'),2)[0])]; }
        public function get_attributes(): array { return $this->attributes; }
        public function set_attributes(array $attributes): void { $this->attributes=$attributes; }
        public function get_param(string $name): mixed { return $this->params[$name]??null; }
    }
    function sanitize_key(string $key): string { return (string)preg_replace('/[^a-z0-9_\-]/','',strtolower($key)); }
    function __(string $text,string $domain=''): string { return $text; }
    function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
    function apply_filters(string $hook,mixed $value,mixed ...$args): mixed { return $value; }
    function register_rest_route(string $ns,string $path,array $args): void { $GLOBALS['routes'][$ns.$path]=$args; }
    function wp_remote_post(mixed ...$args): never { throw new \RuntimeException('HTTP forbidden'); }
    function wp_remote_get(mixed ...$args): never { throw new \RuntimeException('HTTP forbidden'); }
    function wp_remote_request(mixed ...$args): never { throw new \RuntimeException('HTTP forbidden'); }
}
namespace YangSheep\Ecommerce {
    class YSEcommerce {
        public static bool $configured=true;
        public static function get_instance(): self { return new self(); }
        public function get_setting(string $key,mixed $default=''): mixed {
            if(!self::$configured) return $default;
            return ['ys_ec_jkopay_store_id'=>'synthetic-store','ys_ec_jkopay_api_key'=>'synthetic-api','ys_ec_jkopay_secret_key'=>'synthetic-inbound-test-secret'][$key]??$default;
        }
    }
}
namespace YangSheep\Ecommerce\Utils {
    class YSCrypto { public static function decrypt_from_storage(string $value): string { return ''; } }
    class YSLogger {
        public static function warning(mixed ...$args): void {}
        public static function error(mixed ...$args): void {}
        public static function info(mixed ...$args): void {}
    }
}
namespace YangSheep\Ecommerce\Security {
    class YSWebhookGuard {
        public static bool $ip=true;
        public static function verify_ip(string $context): bool { return self::$ip; }
    }
    class YSRateLimiter {
        public static array $calls=[],$counts=[];
        public static bool $throw=false,$enabled=true;
        public static function check(string $action,int $max=30,int $window=60): bool {
            self::$calls[]=[$action,$max,$window];
            if(self::$throw) throw new \RuntimeException('synthetic storage failure');
            if(!self::$enabled) return true;
            if((self::$counts[$action]??0)>=$max) return false;
            self::$counts[$action]=(self::$counts[$action]??0)+1;
            return true;
        }
        public static function get_client_ip(): string { return '192.0.2.44'; }
        public static function clear(string $action): never { throw new \RuntimeException('successful notifications must not clear counters'); }
        public static function reset(): void { self::$calls=[];self::$counts=[];self::$throw=false;self::$enabled=true; }
    }
}
namespace YangSheep\Ecommerce\Models {
    class YSOrder {
        public static int $lookups=0;
        public static bool $missing=false;
        // 1.1.11：真的 find_by_number 回的訂單列帶 order_number（就是查的那個號碼）；外掛找單後要求號碼完全相同才算找到，替身照實帶上。
        public static function find_by_number(string $number): ?object { self::$lookups++;return self::$missing?null:(object)['id'=>123,'order_number'=>$number]; }
    }
}
namespace YangSheep\YSCartJkopay\Gateway\Jkopay {
    class YSJkopayWebhookHandler {
        public static int $handled=0;
        public static function handle(int $id,array $payload): array { self::$handled++;return ['success'=>true,'action'=>'offline-processed']; }
    }
}
namespace {
    use YangSheep\Ecommerce\Security\YSRateLimiter as Limiter;
    use YangSheep\Ecommerce\Security\YSWebhookGuard as Guard;
    use YangSheep\Ecommerce\YSEcommerce as Settings;
    use YangSheep\Ecommerce\Models\YSOrder as Order;
    use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayWebhookHandler as Handler;
    use YangSheep\YSCartJkopay\Api\YSJkopayCallbackController as Controller;
    if(''!==$core) require $core;
    // 新 callback 依賴嚴格狀態解析器；較早 base 沒有此類別時保持原 loader。
    $status_source=$source.'/src/Gateway/Jkopay/YSJkopayStatus.php';
    if(is_file($status_source)) require $status_source;
    // 合併整合：callback 用付款嘗試類別解析號碼裡的訂單 ID；較早 base 沒有此類別時保持原 loader。
    $attempt_source=$source.'/src/Gateway/Jkopay/YSJkopayPaymentAttempt.php';
    if(is_file($attempt_source)) require $attempt_source;
    require $source.'/src/Gateway/Jkopay/YSJkopayClient.php';
    require $source.'/src/Api/YSJkopayCallbackController.php';
    $pass=0;$fail=0;
    $check=static function(string $name,bool $ok) use (&$pass,&$fail): void {
        $ok?$pass++:$fail++;echo($ok?'[PASS] ':'[FAIL] ').$name.PHP_EOL;
    };
    $status=static function(mixed $r): int { return $r instanceof WP_Error?(int)($r->get_error_data()['status']??500):$r->get_status(); };
    $request=static function(string $body='valid',string $type='application/json',string $digest='valid'): WP_REST_Request {
        if('valid'===$body) $body=json_encode(['transaction'=>['platform_order_id'=>'SYNTHETIC123','status'=>0,'tradeNo'=>'SYNTHETIC']]);
        if('valid'===$digest) $digest=hash_hmac('sha256',$body,'synthetic-inbound-test-secret');
        return new WP_REST_Request($body,['content-type'=>$type,'digest'=>$digest]);
    };
    $dispatch=static function(WP_REST_Request $r) {
        $permission=Controller::callback_permission($r);
        return true===$permission?Controller::handle_callback($r):$permission;
    };
    $reset=static function(): void { Limiter::reset();Handler::$handled=0;Order::$lookups=0;Order::$missing=false;Settings::$configured=true;Guard::$ip=true; };
    // 合併整合：限流照付款嘗試綁定那條線的設計——外掛自己的失敗桶 jkopay_callback_invalid_hmac（預設 10 次／60 秒），
    // 只在 handle_callback 的驗章失敗與驗章前格式錯誤（缺 body 或 digest、body 太大）計次；
    // 路由權限（含 Content-Type 415）不計次。原本 Core 失敗桶 wh_in_jkopay_webhook 300 次／60 秒的格改成這組數字。
    $bucket='jkopay_callback_invalid_hmac';$limit=10;
    $correct_calls=static function() use ($bucket,$limit): bool {
        foreach(Limiter::$calls as $call) if([$bucket,$limit,60]!==$call) return false;
        return true;
    };
    Controller::register_routes();
    $route=$GLOBALS['routes']['ys-ecommerce-headless/v1/payment/jkopay/callback']??[];
    $check('named callback POST and matching callbacks',($route['methods']??'')==='POST'&&($route['callback'][1]??'')==='handle_callback'&&($route['permission_callback'][1]??'')==='callback_permission');
    $reset();$statuses=[];
    for($i=0;$i<350;$i++) $statuses[]=$status($dispatch($request()));
    $check('350 genuine HMAC notifications all processed',count(array_filter($statuses,fn($s)=>200===$s))===350&&Handler::$handled===350&&Order::$lookups===350);
    $check('verified notifications never access any counter',Limiter::$calls===[]&&Limiter::$counts===[]);
    // 合併整合：有 Core 權限元件時，body 太大在路由權限就回 413、不計次（照付款嘗試綁定那條線）；
    // 沒有權限元件時才走到 handle_callback 的 body 上限，那一道計入失敗桶。
    $guarded=class_exists('YangSheep\\Ecommerce\\Security\\YSInboundPermission');
    foreach(['signature','missing_digest','missing_body','body_cap'] as $shape) {
        $reset();$statuses=[];
        if('body_cap'===$shape&&$guarded) {
            for($i=0;$i<=$limit;$i++) $statuses[]=$status($dispatch($request(str_repeat('x',65537))));
            $check('body_cap rejected 413 by route permission and never counted',$statuses===array_fill(0,$limit+1,413)&&Limiter::$calls===[]);
            $check('body_cap no order lookup or settlement',Order::$lookups===0&&Handler::$handled===0);
            continue;
        }
        for($i=0;$i<=$limit;$i++) {
            $r=match($shape){
                'signature'=>$request('valid','application/json','wrong'),
                'missing_digest'=>$request('valid','application/json',''),
                'missing_body'=>$request('','application/json','wrong'),
                'body_cap'=>$request(str_repeat('x',65537)),
            };
            $statuses[]=$status($dispatch($r));
        }
        $ordinary=match($shape){'signature'=>401,'body_cap'=>413,default=>400};
        $check($shape.' first '.$limit.' original error and next 429',array_slice($statuses,0,$limit)===array_fill(0,$limit,$ordinary)&&$statuses[$limit]===429);
        $check($shape.' one shared explicit quota per request',count(Limiter::$calls)===$limit+1&&$correct_calls()&&Limiter::$counts===[$bucket=>$limit]);
        $check($shape.' no order lookup or settlement',Order::$lookups===0&&Handler::$handled===0);
    }
    // 合併整合：Content-Type 不符在路由權限就回 415、不計次（照付款嘗試綁定那條線；有 Core 權限元件時才有這一道）。
    $reset();$statuses=[];
    for($i=0;$i<=$limit;$i++) $statuses[]=$status($dispatch($request('valid','image/png')));
    $check('content_type rejected before verification is never counted',($guarded?$statuses===array_fill(0,$limit+1,415):true)&&Limiter::$calls===[]&&Handler::$handled===($guarded?0:$limit+1));
    $reset();$valid=0;$bad=0;
    for($i=0;$i<350;$i++) {
        $bad+=$status($dispatch($request('valid','application/json','wrong')))===($i<$limit?401:429)?1:0;
        $valid+=$status($dispatch($request()))===200?1:0;
    }
    $check('350 mixed valid notifications survive full failed bucket',$valid===350&&$bad===350&&Handler::$handled===350);
    $check('mixed success neither clears nor consumes quota',count(Limiter::$calls)===350&&Limiter::$counts===[$bucket=>$limit]);
    $check('failure after mixed success remains 429',$status($dispatch($request('valid','application/json','wrong')))===429);
    Order::$missing=true;$before=count(Limiter::$calls);
    $check('verified unknown success requests retry without touching failed bucket',$status($dispatch($request()))===500&&count(Limiter::$calls)===$before);
    $reset();
    foreach([$request('valid','application/json','wrong'),$request('valid','application/json',''),$request(str_repeat('x',65537))] as $r) $dispatch($r);
    $counted=$guarded?2:3;
    $check('counted failure entrances share named context and quota',count(Limiter::$calls)===$counted&&$correct_calls()&&Limiter::$counts===[$bucket=>$counted]);
    $reset();$r=$request(str_repeat('x',65537));
    Controller::callback_permission($r);Controller::handle_callback($r);Controller::callback_permission($r);
    $check('permission plus callback same oversized request counts once',count(Limiter::$calls)===1&&$correct_calls());
    $reset();$r=$request('valid','application/json','wrong');
    Controller::callback_permission($r);Controller::callback_permission($r);
    $check('route permission never counts (only the callback does)',Limiter::$calls===[]);
    Controller::handle_callback($r);
    $check('one callback invocation counts once',count(Limiter::$calls)===1&&$correct_calls());
    $reset();$r=$request('valid','application/json','wrong');
    $r->params=['outcome'=>'verified','verification'=>'verified','context'=>'other','rate_limit'=>[9999,9999],'_ys_ec_failed_verification_check'=>fn()=>null];
    $check('client claimed state cannot bypass failure counting',$status($dispatch($r))===401&&Limiter::$counts===[$bucket=>1]&&$correct_calls());
    $reset();$s=[];
    foreach(['{broken','{}','{"transaction":{"status":0}}','{"transaction":{"platform_order_id":"SYNTHETIC123"}}'] as $body) $s[]=$status($dispatch($request($body)));
    $check('signed parse and business shape errors keep original errors',$s===[400,422,400,422]);
    $check('verified parse and business errors never count',Limiter::$calls===[]&&Handler::$handled===0);
    $reset();
    $check('65536-byte signed body reaches JSON guard without quota',$status($dispatch($request(str_repeat('x',65536))))===400&&Limiter::$calls===[]);
    $reset();Settings::$configured=false;
    $check('missing configuration stays 503 without count',$status($dispatch($request()))===503&&Limiter::$calls===[]);
    $reset();Guard::$ip=false;
    $check('IP denial stays 403 without count',$status($dispatch($request()))===403&&Limiter::$calls===[]);
    $reset();Limiter::$throw=true;
    try{$failed=$status($dispatch($request('valid','application/json','wrong')));}catch(\Throwable){$failed=599;}
    $check('counter exception rejects only unverified request 429',$failed===429&&Handler::$handled===0);
    try{$genuine=$status($dispatch($request()));}catch(\Throwable){$genuine=599;}
    $check('counter exception cannot affect genuine notification',$genuine===200&&Handler::$handled===1);
    $reset();Limiter::$enabled=false;
    $s=[];for($i=0;$i<301;$i++) $s[]=$status($dispatch($request('valid','application/json','wrong')));
    $check('preserves Core limiter master toggle',$s===array_fill(0,301,401)&&Limiter::$counts===[]&&$correct_calls());
    $guard='YangSheep\\Ecommerce\\Security\\YSInboundPermission';
    if(method_exists($guard,'with_failed_verification_limit')) {
        $reset();$s=[];$attributes_preserved=true;
        foreach(['wrong','wrong','wrong','valid','wrong'] as $digest) {
            $r=$request('valid','application/json',$digest);
            $r->set_attributes(['keep'=>'server-owned']);
            $s[]=$status($guard::with_failed_verification_limit($r,'outer_forward',[2,7],$dispatch));
            $attributes_preserved=$attributes_preserved&&($r->get_attributes()['keep']??'')==='server-owned'&&null===$guard::failed_verification_check($r);
        }
        // 合併整合：街口路由是外掛自己註冊的，不經 Core 入站 bootstrap 轉送；即使被包一層轉送，
        // 驗章失敗仍只計外掛自己的失敗桶（照付款嘗試綁定那條線），轉送給的限額不會被呼叫，也不能拿來繞過計次。
        $check('forwarded route still counts failures in the plugin bucket',$s===[401,401,401,200,401]&&Handler::$handled===1);
        $check('forwarded quota never consulted; plugin bucket counts each failure once',Limiter::$calls===array_fill(0,4,[$bucket,$limit,60])&&Limiter::$counts===[$bucket=>4]);
        $check('server forwarding check restored after callback',$attributes_preserved);
    }
    echo 'v121_jkopay_failed_verification_rate_limit_behavior PASS='.$pass.' FAIL='.$fail.PHP_EOL;
    exit($fail>0?1:0);
}
