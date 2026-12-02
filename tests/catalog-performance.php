<?php
/** Standalone catalog/schema regression checks; no database, fixtures or network. */
declare(strict_types=1);
namespace {
    set_error_handler(static function(int $severity,string $message,string $file,int $line): never { throw new \ErrorException($message,0,$severity,$file,$line); });
    const ARRAY_A = 'ARRAY_A';
    const DAY_IN_SECONDS = 86400;
    final class WP_Error {
        public function __construct(public string $code, public string $message, public array $data) {}
    }
    function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
    function get_option(string $name): mixed { return $GLOBALS['schemaVersion']; }
    function current_user_can(string $cap): bool { return $GLOBALS['canManage'] || $cap !== 'sdd_manage_settings'; }
    function _prime_post_caches(array $ids, bool $terms, bool $meta): void {}
    function wp_generate_uuid4(): string { return 'request-id'; }
    function add_filter(mixed ...$args): void {}
    function register_rest_route(string $namespace, string $path, array $route): void { $GLOBALS['routes'][$path]=$route; }
    final class CatalogDatabase {
        public string $prefix='wp_', $posts='wp_posts', $postmeta='wp_postmeta', $options='wp_options';
        public string $term_relationships='wp_term_relationships', $term_taxonomy='wp_term_taxonomy', $terms='wp_terms';
        public array $queries=[];
        public bool $healthy=false;
        public function get_charset_collate(): string { return ''; }
        public function prepare(string $sql, mixed ...$args): string {
            return vsprintf(str_replace('%s',"'%s'",$sql),$args);
        }
        public function get_var(string $sql): mixed {
            $this->queries[]=$sql;
            return str_contains($sql,'SELECT ENGINE')?($this->healthy?'InnoDB':'MyISAM'):7;
        }
        private function definition(string $sql): string {
            foreach (\SDD\Schema::definitions() as $name=>$definition) {
                if (str_contains($sql,'`'.\SDD\Schema::table($name).'`')) { return $definition; }
            }
            throw new \RuntimeException('Unexpected metadata query: '.$sql);
        }
        public function get_col(string $sql): array {
            $this->queries[]=$sql;
            if (!str_starts_with($sql,'SHOW COLUMNS')) { return []; }
            preg_match_all('/^ ([a-z_]+) (?:bigint|varchar|char|longtext|datetime)/m',$this->definition($sql),$matches);
            return $matches[1];
        }
        public function get_results(string $sql, string $format): array {
            $this->queries[]=$sql;$rows=[];
            preg_match_all('/^ (PRIMARY KEY|UNIQUE KEY ([a-z_]+)|KEY ([a-z_]+))\s+\(([^)]+)\)/m',$this->definition($sql),$matches,PREG_SET_ORDER);
            foreach ($matches as $index) {
                $name=$index[1]==='PRIMARY KEY'?'PRIMARY':($index[2]?:$index[3]);
                foreach (explode(',',$index[4]) as $column) {
                    $rows[]=['Key_name'=>$name,'Column_name'=>$column,'Non_unique'=>str_starts_with($index[1],'KEY ')?1:0];
                }
            }
            return $rows;
        }
        public function get_row(string $sql, string $format): array {
            $this->queries[]=$sql;
            return ['all'=>'7','recent'=>'2','current'=>'3','expiring'=>'1','upcoming'=>'1'];
        }
    }
}
namespace SDD {
    final class Policy {
        public const STOCK=['instock','outofstock','onbackorder'];
        public static function settings(): array { return ['brand_ids'=>[]]; }
        public static function globalReasons(): array { return Schema::ready()?[]:['schema unavailable']; }
    }
}
namespace {
    require __DIR__.'/../includes/schema.php';
    require __DIR__.'/../includes/catalog.php';
    require __DIR__.'/../includes/api.php';
    $wpdb=new CatalogDatabase();$schemaVersion=\SDD\Schema::VERSION;$canManage=true;$checks=0;
    $check=static function(bool $ok,string $message) use (&$checks): void {
        if (!$ok) { throw new \RuntimeException($message); }$checks++;
    };
    $check(!\SDD\Schema::ready(),'An unhealthy structure must fail');
    $wpdb->healthy=true;$wpdb->queries=[];
    $check(\SDD\Schema::ready(),'A failed check must not be cached');
    $check(count($wpdb->queries)===28,'Initial readiness must validate all 28 metadata queries');
    $wpdb->queries=[];
    $check(\SDD\Schema::ready()&&\SDD\Schema::ready(false)&&$wpdb->queries===[],'Successful structure checks must be reused in this request');
    $schemaVersion='old';
    $check(!\SDD\Schema::ready(),'Cached structure must not bypass version validation');
    $check(\SDD\Schema::ready(false),'Migration can validate structure without requiring the new version');
    $schemaVersion=\SDD\Schema::VERSION;
    $fast=\SDD\Catalog::products(['include_counts'=>'0']);
    $check(!is_wp_error($fast)&&$fast['total']===7&&$fast['tab_counts']===[],'Fast list retains its total without counting other tabs');
    $check(count($wpdb->queries)===3,'Fast empty page needs only catalog total, filtered total and page selection after readiness');
    $check(!str_contains(implode("\n",$wpdb->queries),'MAX(e.id)'),'Fast all-products list must not scan recent events');
    $wpdb->queries=[];
    $counts=\SDD\Catalog::counts([]);
    $check($counts['tab_counts']===['all'=>7,'recent'=>2,'current'=>3,'expiring'=>1,'upcoming'=>1],'Separate endpoint returns integer counts for all five tabs');
    $check(count($wpdb->queries)===1&&!str_contains($wpdb->queries[0],' LIMIT '),'Counts do not hydrate or paginate product rows');
    $wpdb->queries=[];
    $combined=\SDD\Catalog::products([]);
    $check($combined['tab_counts']===$counts['tab_counts'],'Older combined clients retain their counts');
    $check(is_wp_error(\SDD\Catalog::products(['include_counts'=>['0']])),'Malformed opt-out must be rejected');
    $check(is_wp_error(\SDD\Catalog::counts(['scope'=>'unknown'])),'Counts validate the same scope as products');
    $check(is_wp_error(\SDD\Catalog::counts(['brand'=>'123'])),'Counts enforce configured brands');
    $wpdb->queries=[];\SDD\Catalog::counts(['stock_status'=>'outofstock']);
    $check(substr_count($wpdb->queries[0],'outofstock')>=5,'Stock filter applies to every tab count');
    $canManage=false;$wpdb->queries=[];\SDD\Catalog::counts([]);
    $check(!str_contains($wpdb->queries[0],'wp_sdd_temporary_sales'),'Counts cannot disclose temporary plans without permission');
    \SDD\API::register();
    $check($routes['/product-counts']['methods']==='GET','Counts route must be read-only');
    $request=new class { public function get_query_params(): array { return []; } };
    $check(($routes['/product-counts']['callback'])($request)['tab_counts']['all']===7,'Counts route delegates to the catalog');
    echo "$checks catalog/schema checks passed\n";
}
