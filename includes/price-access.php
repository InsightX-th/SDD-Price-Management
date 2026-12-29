<?php
declare(strict_types=1);
namespace SDD;

final class PriceAccess {
    public const PREPARE='sdd_prepare_price_import';

    public static function manage():bool { return TemporarySales::canImport(); }
    public static function prepare():bool { return self::manage()||current_user_can(self::PREPARE); }
    public static function product(int $id):bool { return self::prepare()&&Policy::accessible($id,self::manage()); }

    public static function boot():void {
        add_filter('woocommerce_prevent_admin_access',[self::class,'allowWorkspace']);
        add_action('show_user_profile',[self::class,'profile']);
        add_action('edit_user_profile',[self::class,'profile']);
        add_action('personal_options_update',[self::class,'save']);
        add_action('edit_user_profile_update',[self::class,'save']);
    }
    public static function allowWorkspace(bool $prevent):bool {
        global $pagenow;
        // Allow preparation-only accounts into the SoundDD workspace without granting
        // general WooCommerce or WordPress dashboard access.
        if ($prevent&&$pagenow==='admin.php'&&($_GET['page']??null)==='sdd-stock-price'&&current_user_can(self::PREPARE)) return false;
        return $prevent;
    }
    public static function profile(\WP_User $user):void {
        if (!current_user_can('manage_options')||!current_user_can('edit_user',$user->ID)) return;
        $enabled=!empty($user->caps[self::PREPARE]);
        wp_nonce_field('sdd_price_prepare_'.$user->ID,'sdd_price_prepare_nonce');
        echo '<h2>SoundDD Price Management</h2><table class="form-table"><tr><th scope="row">Price Import Staff</th><td><label><input type="checkbox" name="sdd_price_prepare" value="1" '.checked($enabled,true,false).'> จัดเตรียมและส่งรายการราคาเพื่ออนุมัติ</label><p class="description">ใช้ขอบเขตสิทธิ์ดูสินค้าเดิมของบัญชี ไม่อนุญาตให้ยืนยันหรือแก้ราคาสินค้าโดยตรง</p><p><a href="'.esc_url(Admin::url().'&ai=import').'">ลิงก์หน้าจัดเตรียมราคา</a></p></td></tr></table>';
    }
    public static function save(int $userId):void {
        if (!current_user_can('manage_options')||!current_user_can('edit_user',$userId)||!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['sdd_price_prepare_nonce']??'')),'sdd_price_prepare_'.$userId)) return;
        $user=get_userdata($userId);
        if (!$user) return;
        $old=!empty($user->caps[self::PREPARE]);$new=($_POST['sdd_price_prepare']??'')==='1';
        if ($new===$old) return;
        PriceUpdates::audit('','staff_permission_change_requested',['user_id'=>$userId,'granted'=>$new]);
        if ($new) $user->add_cap(self::PREPARE); else $user->remove_cap(self::PREPARE);
        API::log('price_import_staff_permission_changed',['user_id'=>$userId,'granted'=>$new]);
        PriceUpdates::audit('','staff_permission_changed',['user_id'=>$userId,'granted'=>$new]);
    }
}
