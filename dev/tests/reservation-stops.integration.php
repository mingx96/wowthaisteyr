<?php
/** Opt-in disposable WordPress/SQL test; never run on the restaurant site.
 * wp eval-file /path/to/theme/dev/tests/reservation-stops.integration.php
 * The Operations-shaped fixture routes below are not the production plugin.
 */
if (!defined('WP_CLI') || !WP_CLI || !defined('WOWTHAI_PORTAL_TEST') || WOWTHAI_PORTAL_TEST !== true || home_url() !== 'http://fixture.invalid') exit('Disposable fixture environment required.');
if (!defined('WP_HTTP_BLOCK_EXTERNAL') || !WP_HTTP_BLOCK_EXTERNAL || !has_filter('pre_wp_mail')) WP_CLI::error('Block outbound HTTP and mail first.');
if (class_exists('WooCommerce') || isset(rest_get_server()->get_routes()['/wowthai-operations/v1/reservations'])) WP_CLI::error('Use the isolated theme-only fixture; no real Operations plugin.');

foreach (['hours','pickup','hours-api','reservation-stops-api','reservations-front'] as $file) require_once dirname(__DIR__,2).'/inc/'.$file.'.php';
$GLOBALS['stop_checks']=0;
function stop_expect($condition,$message) { $GLOBALS['stop_checks']++; if (!$condition) throw new RuntimeException($message); }
function stop_api($path,$method='GET',$body=[],$nonce=true) {
    $r=new WP_REST_Request($method,$path);
    if ($nonce) $r->set_header('X-WP-Nonce',wp_create_nonce('wp_rest'));
    if ($method==='GET') foreach ($body as $k=>$v) $r->set_param($k,$v);
    else { $r->set_header('Content-Type','application/json'); $r->set_body(wp_json_encode($body)); }
    return rest_do_request($r);
}
function stop_status($r,$code,$message) { stop_expect($r->get_status()===$code,$message.' ('.$r->get_status().')'); return $r->get_data(); }
// Core REST was initialized above before includes. Register the real theme routes now.
do_action('rest_api_init',rest_get_server());
register_post_type('tischanfrage',['public'=>false]);
$created=[]; $callbacks=0;
register_rest_route('wowthai-operations/v1','/reservations',[
    'methods'=>'POST','permission_callback'=>static fn()=>current_user_can('edit_shop_orders'),
    'callback'=>static function($r) use (&$created,&$callbacks) {
        $callbacks++; $id=wp_insert_post(['post_type'=>'tischanfrage','post_status'=>'publish','post_title'=>'Synthetic intake fixture']);
        $created[]=$id;
        foreach (['date'=>$r['date'],'time'=>$r['time'],'status'=>'pending'] as $k=>$v) update_post_meta($id,'_res_'.$k,$v);
        return ['id'=>$id];
    },
]);
register_rest_route('wowthai-operations/v1','/reservations/(?P<id>\d+)',[
    'methods'=>'PATCH','permission_callback'=>static fn()=>current_user_can('edit_shop_orders'),
    'callback'=>static function($r) { update_post_meta($r['id'],'_res_status',$r['status']); return ['id'=>(int)$r['id']]; },
]);
$keys=['wowthai_reservation_stops','wowthai_weekly_hours','wowthai_special_days'];
$before=[]; foreach ($keys as $k) $before[$k]=get_option($k,null);
$users=[]; $connection=null; $fault=null; $redirect=null; $failure=null;
try {
    wp_set_current_user(1);
    delete_option('wowthai_reservation_stops');
    update_option('wowthai_weekly_hours',array_fill(1,7,[['11:00','21:00']]));
    update_option('wowthai_special_days',[]);
    $date=wowthai_now()->modify('+7 days')->setTime(0,0); $ymd=$date->format('Y-m-d');
    $url='/wowthai-hours/v1/reservation-stop';
    foreach (['staff','customer'] as $kind) {
        $id=wp_insert_user(['user_login'=>'stop-fixture-'.$kind.'-'.wp_generate_password(8,false),'user_pass'=>wp_generate_password(),'role'=>'subscriber']);
        stop_expect(!is_wp_error($id),'synthetic '.$kind.' user'); $users[$kind]=$id;
    }
    (new WP_User($users['staff']))->add_cap('edit_shop_orders');
    wp_set_current_user($users['staff']);
    $read=stop_api($url,'GET',['date'=>$ymd]); $initial=stop_status($read,200,'staff reads default');
    stop_expect($initial['scope']==='open' && $initial['can_edit']===true,'staff edits intake only');
    stop_expect(get_option('wowthai_reservation_stops',null)===null,'GET never seeds option');
    stop_expect(str_contains($read->get_headers()['Cache-Control']??'','no-store'),'staff config no-store');
    stop_status(stop_api('/wowthai-hours/v1/schedule/weekly','PUT'),403,'same staff cannot edit kitchen schedule');
    $draft=['date'=>$ymd,'scope'=>'all','revision'=>$initial['revision']];
    stop_status(stop_api($url,'PUT',$draft,false),403,'missing nonce rejected');
    wp_set_current_user(0); stop_status(stop_api($url,'GET',['date'=>$ymd]),401,'anonymous read denied'); stop_status(stop_api($url,'PUT',$draft),401,'anonymous write denied');
    wp_set_current_user($users['customer']); stop_status(stop_api($url,'PUT',$draft),403,'customer write denied');
    wp_set_current_user($users['staff']);
    $pickup=wowthai_pickup_slots_for_date($date,wowthai_now(),false,false); $ranges=wowthai_hours_ranges_for_date($date); $schema=wowthai_schema_opening_hours();
    $saved=stop_status(stop_api($url,'PUT',$draft),200,'full-day stop saved');
    stop_expect(get_option('wowthai_reservation_stops')===[$ymd=>'all'],'SQL option persisted');
    stop_expect(wowthai_reservation_slots($date)===[],'booking slots stopped');
    stop_expect(wowthai_pickup_slots_for_date($date,wowthai_now(),false,false)===$pickup && wowthai_hours_ranges_for_date($date)===$ranges && wowthai_schema_opening_hours()===$schema,'pickup/kitchen/schema untouched');
    $pub=stop_status(stop_api('/wowthai-hours/v1/availability','GET',['date'=>$ymd]),200,'public projection');
    stop_expect($pub['reservation_slots']===[] && $pub['reservation_message']!=='' && $pub['ranges']===$ranges,'public stop independent from kitchen');
    stop_expect(!isset($pub['stops']) && !isset($pub['can_edit']),'private configuration excluded');
    stop_status(stop_api($url,'PUT',$draft),409,'stale same-day writer denied');
    wp_set_current_user(0);
    stop_status(stop_api('/wowthai-operations/v1/reservations','POST',['date'=>$ymd,'time'=>'12:00']),401,'anonymous create keeps original permission rejection');
    wp_set_current_user($users['customer']);
    stop_status(stop_api('/wowthai-operations/v1/reservations','POST',['date'=>$ymd,'time'=>'12:00']),403,'customer create keeps original permission rejection');
    wp_set_current_user($users['staff']);
    stop_status(stop_api('/wowthai-operations/v1/reservations','POST',['date'=>$ymd,'time'=>'12:00']),409,'core REST stops create before plugin callback');
    stop_expect($callbacks===0 && !$created,'blocked POST never reaches transaction callback');
    // A cached guest form is checked again by the real handler before insert/mail.
    $redirect=static function($location) { throw new RuntimeException('fixture_redirect:'.$location); };
    add_filter('wp_redirect',$redirect,-999);
    $_POST=['wowthai_reservation_nonce'=>wp_create_nonce('wowthai_make_reservation'),'res_consent'=>'1','res_name'=>'Synthetic guest','res_phone'=>'+43000000000','res_email'=>'','res_date'=>$ymd,'res_time'=>'12:00','res_party'=>'2'];
    $guest_blocked=false;
    try { wowthai_handle_reservation_post(); } catch (RuntimeException $e) { $guest_blocked=str_contains($e->getMessage(),'res_err=stopped'); }
    remove_filter('wp_redirect',$redirect,-999); $redirect=null; $_POST=[];
    stop_expect($guest_blocked && count(get_posts(['post_type'=>'tischanfrage','fields'=>'ids','posts_per_page'=>-1]))===0,'stale guest form rejected before DB insert');
    $partial=stop_status(stop_api($url,'PUT',['date'=>$ymd,'scope'=>'lunch','revision'=>$saved['revision']]),200,'partial stop persisted');
    stop_status(stop_api('/wowthai-operations/v1/reservations','POST',['date'=>$ymd,'time'=>'15:30']),409,'lunch boundary blocked');
    $booking=stop_status(stop_api('/wowthai-operations/v1/reservations','POST',['date'=>$ymd,'time'=>'16:00']),200,'unblocked boundary reaches fixture callback');
    $all=stop_status(stop_api($url,'PUT',['date'=>$ymd,'scope'=>'all','revision'=>$partial['revision']]),200,'stop after existing booking');
    stop_expect(get_post_meta($booking['id'],'_res_status',true)==='pending' && get_post_meta($booking['id'],'_res_time',true)==='16:00','existing booking not changed');
    stop_status(stop_api('/wowthai-operations/v1/reservations/'.$booking['id'],'PATCH',['status'=>'confirmed']),200,'existing booking can still be confirmed');
    stop_expect(get_post_meta($booking['id'],'_res_status',true)==='confirmed','status persisted');
    $connection=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
    stop_expect((string)$connection->get_var($connection->prepare('SELECT GET_LOCK(%s,0)',wowthai_hours_api_lock_name()))==='1','separate SQL connection holds lock');
    $reopen=['date'=>$ymd,'scope'=>'open','revision'=>$all['revision']];
    stop_status(stop_api($url,'PUT',$reopen),503,'contending SQL writer rejected');
    $connection->get_var($connection->prepare('SELECT RELEASE_LOCK(%s)',wowthai_hours_api_lock_name()));
    $fault=static fn($new,$old)=>$old; add_filter('pre_update_option_wowthai_reservation_stops',$fault,10,2);
    stop_status(stop_api($url,'PUT',$reopen),503,'failed WP option write reported');
    remove_filter('pre_update_option_wowthai_reservation_stops',$fault,10); $fault=null;
    stop_expect((string)$connection->get_var($connection->prepare('SELECT IS_FREE_LOCK(%s)',wowthai_hours_api_lock_name()))==='1','failed write releases SQL lock');
    stop_status(stop_api($url,'PUT',$reopen),200,'reopen saves');
    stop_expect(count(wowthai_reservation_slots($date))>0 && get_option('wowthai_reservation_stops')===[],'reopen restores weekly slots');
    stop_expect($callbacks===1,'only deliberately unblocked synthetic create reached callback');
} catch (Throwable $e) { $failure=$e; }
finally {
    if ($fault) remove_filter('pre_update_option_wowthai_reservation_stops',$fault,10);
    if ($redirect) remove_filter('wp_redirect',$redirect,-999);
    if ($connection) { $connection->get_var($connection->prepare('SELECT RELEASE_LOCK(%s)',wowthai_hours_api_lock_name())); $connection->close(); }
    wp_set_current_user(1); foreach ($created as $id) wp_delete_post($id,true);
    require_once ABSPATH.'wp-admin/includes/user.php'; foreach ($users as $id) wp_delete_user($id);
    foreach ($before as $k=>$v) { if ($v===null) delete_option($k); else update_option($k,$v); }
    wowthai_hours_api_refresh_options();
}
if ($failure) WP_CLI::error($failure->getMessage());
WP_CLI::success($GLOBALS['stop_checks'].' reservation intake REST/database assertions; WP '.get_bloginfo('version').', PHP '.PHP_VERSION.'; synthetic records removed, options restored.');
