<?php
declare(strict_types=1);

namespace SDD {
    final class CloudflareClient {
        public static function zone(): string { return 'fixture-zone'; }
    }
    final class CacheDiscovery {
        public static function urls(bool $dry, int $id, int $parent): array {
            return [['url'=>'https://fixture.test/deals/'], ['url'=>'https://fixture.test/shop/']];
        }
    }
}

namespace {
    final class WC_Product {
        public function is_type(string $type): bool { return $type === 'variation'; }
        public function get_parent_id(): int { return 10; }
        public function get_id(): int { return 11; }
    }
    function get_permalink(int $id): string { return home_url('/product/'.$id.'/'); }
    function home_url(string $path): string { return 'https://fixture.test'.$path; }
    function wp_parse_url(string $url, int $part = -1): mixed { return parse_url($url,$part); }
    function wp_count_posts(string $type): object { return (object)['publish'=>1]; }
    function wc_get_page_permalink(string $page): string { return home_url('/'.$page.'/'); }
    function wc_get_page_id(string $page): int { return 5; }
    function taxonomy_exists(string $taxonomy): bool { return true; }
    function wp_get_object_terms(int $id, string $taxonomy, array $args): array { return ['product_cat'=>[7],'product_brand'=>[8]][$taxonomy]??[]; }
    function is_taxonomy_hierarchical(string $taxonomy): bool { return $taxonomy==='product_cat'; }
    function get_ancestors(int $id, string $taxonomy, string $type): array { return [6]; }
    function get_term_link(int $id, string $taxonomy): string { return home_url('/'.$taxonomy.'/'.$id.'/'); }
    function is_wp_error(mixed $value): bool { return false; }
    function get_option(string $name): string { return '/%postname%/'; }

    require __DIR__.'/../includes/cache-urls.php';

    $check=static function (bool $ok,string $message): void {
        if (!$ok) { throw new RuntimeException($message); }
        echo "PASS $message\n";
    };
    $product=new WC_Product();
    $settings=['dry_run'=>false,'extra_urls'=>[home_url('/special/'),home_url('/special/?view=grid'),home_url('/deals/')]];
    $legacy=\SDD\CacheURLs::snapshot($product,$settings);
    $new=\SDD\CacheURLs::snapshot($product,$settings+['purge_page_urls'=>true]);
    $group=static function (array $snapshot): array {
        $grouped=[];
        foreach (\SDD\CacheURLs::batch($snapshot,0)['items'] as $target) { $grouped[$target['url']][]=$target; }
        return $grouped;
    };
    $legacyTargets=$group($legacy);
    $newTargets=$group($new);
    $check(($legacyTargets[home_url('/product/10/')][0]['kind']??'')==='prefix','Legacy mode retains product prefix targets');
    foreach (['/product/10/','/','/deals/','/special/','/special/?view=grid'] as $path) {
        $url=home_url($path);
        $expected=[['url'=>$url]];
        foreach (['desktop','mobile','tablet'] as $device) {
            $expected[]=['url'=>$url,'headers'=>['CF-Device-Type'=>$device]];
        }
        $check($newTargets[$url]===$expected,'Exact target preserves URL and device variants for '.$path);
    }
    foreach (['/shop/','/product_cat/7/','/product_cat/6/','/product_brand/8/'] as $path) {
        $url=home_url($path);
        $check($newTargets[$url]===[['url'=>$url,'kind'=>'prefix']],'Archive retains prefix coverage for '.$path);
    }
    $check(!isset($newTargets[home_url('/product/11/')]),'Variation uses the parent permalink');
    $check($group($legacy)===$legacyTargets,'Persisted legacy targets replay with their original scope');
}
