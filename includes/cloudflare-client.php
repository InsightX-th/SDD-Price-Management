<?php
declare(strict_types=1);
namespace SDD;

/** Fixed endpoint and sanitized results only. No caller-supplied destination or credentials. */
final class CloudflareClient {
    public static function zone(): string { $saved=(array)get_option('sdd_cf_connection',[]); return (string)($saved['zone'] ?? (defined('SDD_CF_ZONE_ID') ? trim((string)SDD_CF_ZONE_ID) : '')); }
    private static function token(): string {
        $saved=(array)get_option('sdd_cf_connection',[]);
        if (isset($saved['cipher'])) {
            if (!function_exists('openssl_decrypt')) { return ''; }
            $value=openssl_decrypt((string)base64_decode($saved['cipher'],true),'aes-256-gcm',hash('sha256',wp_salt('auth'),true),OPENSSL_RAW_DATA,(string)base64_decode($saved['iv'],true),(string)base64_decode($saved['tag'],true));
            return is_string($value)?$value:'';
        }
        return defined('SDD_CF_API_TOKEN') ? trim((string)SDD_CF_API_TOKEN) : trim((string)getenv('SDD_CF_API_TOKEN'));
    }
    public static function connection(): array {
        $saved = (array)get_option('sdd_cf_connection', []);
        $zone = self::zone();
        $token = self::token();
        $hasToken = $token !== '';
        $matches = self::verificationMatches($saved, $zone, $token);
        $failure = $matches ? self::verificationFailure($saved) : null;
        return [
            'zone_id' => $zone,
            'zone_name' => (string)($saved['zone_name']??''), 'plan'=>(string)($saved['plan']??''),
            'has_token' => $hasToken,
            'verified_at' => $matches ? gmdate('c', $saved['verified_at']) : null,
            'verification_state' => $matches && !$failure ? 'verified' : ($hasToken ? 'recheck_required' : 'unconfigured'),
            'last_failure' => $failure,
        ];
    }
    private static function verificationMatches(array $saved, string $zone, string $token): bool {
        return $token !== '' && preg_match('/^[a-f0-9]{32}$/D', $zone) === 1
            && is_string($saved['verification_id'] ?? null) && $saved['verification_id'] !== ''
            && is_string($saved['verified'] ?? null) && is_int($saved['verified_at'] ?? null)
            && $saved['verified_at'] > 0 && ($saved['home'] ?? '') === home_url('/')
            && ($saved['environment'] ?? '') === wp_get_environment_type()
            && hash_equals($saved['verified'], hash('sha256', $zone . ':' . $token));
    }
    private static function verificationFailure(array $saved): ?string {
        $failure = (array)get_option('sdd_cf_verification_failure', []);
        $code = $failure['code'] ?? null;
        return ($failure['id'] ?? '') === $saved['verification_id'] && is_string($code) ? $code : null;
    }
    public static function hasSavedCredentials(): bool {
        $saved = (array)get_option('sdd_cf_connection', []);
        return isset($saved['cipher']);
    }
    public static function verified(): bool {
        $saved = (array)get_option('sdd_cf_connection', []);
        return self::verificationMatches($saved, self::zone(), self::token()) && !self::verificationFailure($saved);
    }
    private static function invalidateVerification(array $verified, string $zone, string $token, string $code): void {
        if (!in_array($code, ['cloudflare_401','cloudflare_403','cloudflare_404'], true)
            || !self::verificationMatches($verified, $zone, $token)) { return; }
        $current = (array)get_option('sdd_cf_connection', []);
        if (($current['verification_id'] ?? null) !== $verified['verification_id']) { return; }
        // Keep the failure separate so a delayed request cannot overwrite newly saved credentials.
        update_option('sdd_cf_verification_failure', ['id'=>$verified['verification_id'], 'code'=>$code], false);
    }
    private static function connectionError(string $code): \WP_Error {
        [$message, $status] = match ($code) {
            'network' => ['WordPress ติดต่อ Cloudflare ไม่ได้ ให้ผู้ดูแลเซิร์ฟเวอร์ตรวจเครือข่าย DNS และ TLS แล้วลองใหม่', 503],
            'cloudflare_401' => ['Cloudflare ไม่ยอมรับ API Token ตรวจว่า Token ยังใช้งานได้หรือสร้าง Token ใหม่', 400],
            'cloudflare_403' => ['Cloudflare ปฏิเสธสิทธิ์ ตรวจว่า Token มีสิทธิ์ Cache Purge สำหรับ Zone ของเว็บไซต์นี้', 400],
            'cloudflare_404' => ['Cloudflare ไม่พบ Zone ที่เข้าถึงได้ คัดลอก Zone ID จากหน้า Overview ของโดเมน แล้วตรวจขอบเขตของ Token', 400],
            'cloudflare_429' => ['Cloudflare จำกัดจำนวนคำขอชั่วคราว กรุณารอสักครู่แล้วลองใหม่', 429],
            'cloudflare_400', 'cloudflare_422' => ['Cloudflare ไม่รับคำขอตรวจสอบ ตรวจ Zone ID จากหน้า Overview ของโดเมนและที่อยู่เว็บไซต์ใน WordPress', 400],
            default => ['Cloudflare ไม่สามารถยืนยันการเชื่อมต่อได้ในขณะนี้ กรุณาลองใหม่', 502],
        };
        return API::error('connection_failed', $message, $status, ['cloudflare_code'=>$code]);
    }
    /** Read-only verification; no purge or credential write. */
    public static function testConnection(mixed $in): array|\WP_Error {
        if (!current_user_can('sdd_manage_cache') && !current_user_can('manage_options')) return API::error('forbidden','สิทธิ์ไม่เพียงพอ',403);
        if (!is_array($in)||!is_string($in['zone_id']??null)||!is_string($in['api_token']??null)
            ||!preg_match('/^[a-f0-9]{32}$/D',trim($in['zone_id']))) return API::error('invalid_connection','ตรวจ Zone ID และ API Token',400);
        $zone=trim($in['zone_id']); $token=trim($in['api_token']) ?: self::token();
        if (strlen($token)<10||strlen($token)>4096||preg_match('/[^\x21-\x7e]/',$token)) return API::error('invalid_token','กรอก API Token',400);
        $read=static function(string $path)use($token) {
            $response=wp_remote_get('https://api.cloudflare.com/client/v4'.$path,[
                'timeout'=>12,'redirection'=>0,'sslverify'=>true,'headers'=>['Authorization'=>'Bearer '.$token,'Accept'=>'application/json'],
                'limit_response_size'=>65536]);
            if (is_wp_error($response)) return self::connectionError('network');
            $status=(int)wp_remote_retrieve_response_code($response);
            $body=json_decode(wp_remote_retrieve_body($response),true);
            if ($status!==200 || !is_array($body) || empty($body['success'])) return self::connectionError('cloudflare_'.$status);
            return $body['result']??[];
        };
        $result=$read('/zones/'.$zone);
        if (is_wp_error($result)) return $result;
        $name=strtolower((string)($result['name']??''));
        $host=strtolower((string)wp_parse_url(home_url('/'),PHP_URL_HOST));
        $matches=$name!=='' && ($host===$name || str_ends_with($host,'.'.$name));
        if (!$matches || ($result['status']??'')!=='active') return API::error('zone_mismatch','Zone ต้องตรงกับโดเมนเว็บไซต์ที่เปิดใช้งาน',409);
        $account=$result['account']['id']??'';
        $path=str_starts_with($token,'cfat_') && preg_match('/^[a-f0-9]{32}$/D',$account)?'/accounts/'.$account.'/tokens/verify':'/user/tokens/verify';
        $verification=$read($path);
        return ['ok'=>true,'zone'=>$name,'plan'=>(string)($result['plan']['name']??''),'token_active'=>!is_wp_error($verification)&&($verification['status']??'')==='active','purge_verified'=>false];
    }

    public static function connect(mixed $in): array|\WP_Error {
        if (!current_user_can('sdd_manage_cache') && !current_user_can('manage_options')) { return API::error('forbidden','สิทธิ์ไม่เพียงพอ',403); }
        if (!is_array($in)||array_diff(array_keys($in),['zone_id','api_token'])||!is_string($in['zone_id']??null)||!is_string($in['api_token']??null)||!preg_match('/^[a-f0-9]{32}$/D',trim($in['zone_id']))) { return API::error('invalid_connection','ตรวจ Zone ID และ API Token อีกครั้ง',400); }
        $zone=trim($in['zone_id']);$token=trim($in['api_token']);
        if ($token==='') { $token=self::token(); }
        if (strlen($token)<10||strlen($token)>4096||preg_match('/[^\x21-\x7e]/',$token)) { return API::error('invalid_token','กรอก API Token จาก Cloudflare',400); }
        if (!function_exists('openssl_encrypt')) { return API::error('encryption_unavailable','เซิร์ฟเวอร์ยังไม่พร้อมเก็บรหัสเชื่อมต่ออย่างปลอดภัย',503); }
        if (CachePurge::zoneChangeBlocked($zone)) {
            return API::error('cache_zone_has_pending_jobs', 'ยังเปลี่ยน Zone ID ไม่ได้ เพราะมีงานอัปเดตราคาที่ส่งจริงค้างอยู่ ให้จัดการงานเดิมก่อน', 409);
        }
        $previouslyVerified = (array)get_option('sdd_cf_connection', []);
        $details=[];
        if (function_exists('wp_remote_get')) {
            $details=self::testConnection(['zone_id'=>$zone,'api_token'=>$token]);
            if (is_wp_error($details)) return $details;
        }
        $home = home_url('/');
        $environment = wp_get_environment_type();
        // Nonexistent, single public URL: verify purge permission without clearing live product pages.
        $url=set_url_scheme(home_url('/sdd-connection-check-'.wp_generate_uuid4().'/'),'https');
        $r=self::request($zone,$token,['files'=>[$url]], 'connection', []);
        if (!$r['ok']) {
            self::invalidateVerification($previouslyVerified, $zone, $token, $r['code']);
            return self::connectionError($r['code']);
        }
        $iv=random_bytes(12);$tag='';$cipher=openssl_encrypt($token,'aes-256-gcm',hash('sha256',wp_salt('auth'),true),OPENSSL_RAW_DATA,$iv,$tag);
        if ($cipher===false) { return API::error('encryption_failed','ยังบันทึกรหัสเชื่อมต่อไม่ได้ กรุณาลองใหม่',503); }
        if ($home !== home_url('/') || $environment !== wp_get_environment_type()) {
            return API::error('cache_site_changed', 'ที่อยู่เว็บไซต์เปลี่ยนระหว่างการตรวจสอบ กรุณาตรวจการเชื่อมต่อใหม่', 409);
        }
        if (CachePurge::zoneChangeBlocked($zone)) {
            return API::error('cache_zone_has_pending_jobs', 'ยังเปลี่ยน Zone ID ไม่ได้ เพราะมีงานอัปเดตราคาที่ส่งจริงค้างอยู่ ให้จัดการงานเดิมก่อน', 409);
        }
        $saved=['zone'=>$zone,'cipher'=>base64_encode($cipher),'iv'=>base64_encode($iv),'tag'=>base64_encode($tag),'verified'=>hash('sha256',$zone.':'.$token),'home'=>$home,'environment'=>$environment,'verified_at'=>time(),'verification_id'=>wp_generate_uuid4(),'zone_name'=>$details['zone']??'','plan'=>$details['plan']??''];
        update_option('sdd_cf_connection',$saved,false);
        if (get_option('sdd_cf_connection')!==$saved) { return API::error('connection_save_failed','ตรวจการเชื่อมต่อแล้ว แต่บันทึกไม่ได้ กรุณาลองใหม่',503); }
        return ['ok'=>true,'connection'=>self::connection()];
    }
    public static function configured(): bool { return preg_match('/^[a-f0-9]{32}$/D', self::zone()) === 1 && self::token() !== ''; }
    public static function purge(array $files, ?string $expectedZone = null, array $jobIds = [], ?string $runId = null): array {
        $verification = (array)get_option('sdd_cf_connection', []);
        $zone = self::zone();
        $token = self::token();
        if ($expectedZone !== null && $zone !== $expectedZone) { return ['ok'=>false,'permanent'=>true,'code'=>'configuration_changed','retry_after'=>0]; }
        if (!preg_match('/^[a-f0-9]{32}$/D', $zone) || $token === '' || !$files || count($files) > 100) { return ['ok'=>false,'permanent'=>true,'code'=>'configuration','retry_after'=>0]; }
        // Exact allowed URLs + validated header dimensions, even for replayed database payloads.
        foreach ($files as $file) {
            if (!is_array($file) || !CacheURLs::validPayload($file, false)) { return ['ok'=>false,'permanent'=>true,'code'=>'unsafe_target','retry_after'=>0]; }
        }
        $groups=[];
        foreach ($files as $file) {
            if (($file['kind']??'')==='prefix') { $u=wp_parse_url($file['url']);$groups['prefixes'][]=$u['host'].(isset($u['port'])?':'.$u['port']:'').$u['path']; }
            else { $groups['files'][]=$file; }
        }
        foreach ($groups as $kind=>$values) {
            $r = self::request($zone, $token, [$kind=>array_values(array_unique($values,SORT_REGULAR))], $runId ? 'backlog' : 'queue', $jobIds, $runId);
            if (!$r['ok']) {
                self::invalidateVerification($verification, $zone, $token, $r['code']);
                return $r;
            }
        }
        return ['ok'=>true,'permanent'=>false,'code'=>'','retry_after'=>0];
    }
    public static function probeProduct(int $id, ?string $confirmedUrl = null): array|\WP_Error {
        if (!current_user_can('sdd_manage_cache') && !current_user_can('manage_options')) { return API::error('forbidden','สิทธิ์ไม่เพียงพอ',403); }
        $product = wc_get_product($id);
        if ($product && $product->is_type('variation')) { $product = wc_get_product($product->get_parent_id()); }
        $url = $product ? get_permalink($product->get_id()) : false;
        if (!$product || get_post_type($product->get_id()) !== 'product' || $product->get_status() !== 'publish'
            || get_post_field('post_password',$product->get_id(),'raw') !== '' || !is_string($url) || !CacheURLs::allowed($url)
            || untrailingslashit($url) === untrailingslashit(home_url('/'))) {
            return API::error('invalid_product','เลือกสินค้าที่เผยแพร่และมีหน้าสาธารณะบนเว็บไซต์นี้',404);
        }
        if ($confirmedUrl === null) { return ['url'=>$url,'name'=>$product->get_name()]; }
        if ($url !== $confirmedUrl) { return API::error('probe_url_changed','URL สินค้าเปลี่ยน กรุณาตรวจหน้าที่จะล้างอีกครั้ง',409); }
        $result = self::manualPurge(['files'=>[['url'=>$url]]], 'probe', 61);
        return is_wp_error($result) ? $result : $result+['url'=>$url];
    }

    public static function purgeAll(mixed $input): array|\WP_Error {
        if (!current_user_can('sdd_manage_cache') && !current_user_can('manage_options')) { return API::error('forbidden','สิทธิ์ไม่เพียงพอ',403); }
        $site = wp_parse_url(home_url('/'));
        if (!is_array($input) || array_keys($input)!==['hostname'] || !is_string($input['hostname'])
            || empty($site['host']) || trim($input['hostname'])!==$site['host']) {
            return API::error('invalid_confirmation','พิมพ์ชื่อโดเมนของเว็บเพื่อยืนยันการล้างแคชทั้ง Zone',400);
        }
        if (($site['scheme']??'')!=='https') { return API::error('cache_https_required','ต้องใช้เว็บไซต์ HTTPS ก่อนล้างแคชทั้ง Zone',409); }
        return self::manualPurge(['purge_everything'=>true], 'purge_all', 301);
    }

    private static function manualPurge(array $payload, string $origin, int $cooldown): array|\WP_Error {
        global $wpdb;
        $lock = 'sdd:cf:' . substr(hash('sha256', DB_NAME . ':' . $wpdb->prefix), 0, 40);
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== '1') {
            return API::error('probe_busy','กำลังส่งคำขอ Purge จากหน้าจัดการ กรุณารอผลก่อน',409);
        }
        try {
            $zone = self::zone();
            $token = self::token();
            if (!preg_match('/^[a-f0-9]{32}$/D',$zone) || $token === '') {
                return API::error('probe_not_configured','ตั้งค่า Zone ID และ API Token ของ Cloudflare ก่อนทดสอบ',409);
            }
            if (CachePurge::settings()['dry_run']) { return API::error('dry_run','อยู่ในโหมดทดลอง กรุณาเปิดโหมดส่งจริงก่อนดำเนินการ',409); }
            if ($origin==='purge_all' && !CachePurge::liveVerified()) {
                return API::error('live_not_verified','ตรวจการเชื่อมต่อ Cloudflare ก่อนล้างแคชทั้ง Zone',409);
            }
            $wait = max((int)get_option('sdd_cf_probe_after',0),(int)get_option('sdd_cache_throttle_until',0))-time();
            if ($wait > 0) { return API::error('probe_rate_limited','ยังส่ง Purge จากหน้าจัดการซ้ำไม่ได้ กรุณารอ '.$wait.' วินาที',429,['retry_after'=>$wait]); }
            if (!update_option('sdd_cf_probe_after',time()+$cooldown,false)) {
                return API::error('probe_unavailable','ยังเริ่มทดสอบ Purge ไม่ได้ กรุณาลองใหม่ภายหลัง',503);
            }
            $covered=$origin==='purge_all'?CachePurge::zoneCoverage($zone):[];
            $verified=(array)get_option('sdd_cf_connection',[]);
            $result = self::request($zone,$token,$payload,$origin,$covered);
            if (in_array($result['code'],['cloudflare_401','cloudflare_403','cloudflare_404'],true)) {
                self::invalidateVerification($verified,$zone,$token,$result['code']);
                $settings=CachePurge::settings();$settings['dispatch_enabled']=false;
                update_option('sdd_cache_settings',$settings,false);
                update_option('sdd_cache_pause_reason',$result['code'],false);
            }
            if ($origin==='purge_all' && $result['ok']) {
                $count=CachePurge::acknowledgeZoneCoverage($covered);
                if ($count === false) return API::error('coverage_unconfirmed','Cloudflare รับคำขอแล้ว แต่ยังยืนยันสถานะคิวไม่ได้ ตรวจประวัติก่อนส่งซ้ำ',409);
                $result['covered_jobs']=$count;
                if (class_exists(CacheBacklog::class)) CacheBacklog::settleCoveredRun();
            }
            update_option('sdd_cf_probe_after',time()+max($cooldown,(int)$result['retry_after']),false);
            if ($result['code']==='debug_unavailable') {
                return API::error('debug_unavailable','เริ่มบันทึกประวัติไม่ได้ กรุณาตรวจสถานะ Debug ก่อนล้างแคชทั้ง Zone',503);
            }
            return ['ok'=>$result['ok'],'http_status'=>$result['http_status'],'code'=>$result['code'],'covered_jobs'=>$result['covered_jobs']??0];
        } catch (\Throwable) {
            return API::error('purge_unconfirmed','ยังยืนยันผลการส่งไม่ได้ ตรวจประวัติก่อนลองอีกครั้ง',409);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private static function request(string $zone, string $token, array $payload, string $origin, array $jobIds, ?string $runId = null): array {
        $start = hrtime(true);
        $historyId = 0;
        if (class_exists(DebugHistory::class)) {
            $kind = array_key_first($payload);
            $historyId = DebugHistory::startCloudflare($origin, $jobIds, $kind, $kind==='purge_everything' ? 0 : count($payload[$kind]), $start, $runId);
        }
        if ($origin==='purge_all' && !$historyId) {
            return ['ok'=>false,'permanent'=>false,'code'=>'debug_unavailable','retry_after'=>0];
        }
        $start = hrtime(true);
        $r = wp_remote_post('https://api.cloudflare.com/client/v4/zones/' . $zone . '/purge_cache', [
            'timeout'=>12, 'redirection'=>0, 'sslverify'=>true,
            'headers'=>['Authorization'=>'Bearer ' . $token,'Content-Type'=>'application/json'],
            'body'=>wp_json_encode($payload), 'limit_response_size'=>65536,
        ]);
        $networkError = is_wp_error($r);
        $http = $networkError ? 0 : (int)wp_remote_retrieve_response_code($r);
        $body = $networkError ? null : json_decode(wp_remote_retrieve_body($r), true);
        $accepted = $http >= 200 && $http < 300 && is_array($body) && ($body['success'] ?? null) === true && empty($body['errors']);
        if ($historyId) { DebugHistory::finishCloudflare($historyId, $http, $accepted, $start); }
        $meta = in_array($origin,['probe','purge_all'],true) ? ['http_status'=>$http] : [];
        if ($networkError) { return ['ok'=>false,'permanent'=>false,'code'=>'network','retry_after'=>0]+$meta; }
        if ($accepted) { return ['ok'=>true,'permanent'=>false,'code'=>'','retry_after'=>0]+$meta; }
        $header = (string)wp_remote_retrieve_header($r, 'retry-after');
        $after = ctype_digit($header) ? (int)$header : ($header !== '' ? max(0, (int)strtotime($header) - time()) : 0);
        return ['ok'=>false,'permanent'=>in_array($http,[400,401,403,404,422],true), 'code'=>'cloudflare_' . (int)$http, 'retry_after'=>$after]+$meta;
    }
}
