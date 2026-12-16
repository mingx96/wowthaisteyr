<?php
/** Synthetic WordPress boundaries: no real guest, transaction, email or database. */
define('ABSPATH', dirname(__DIR__,2).'/');
$GLOBALS['options']=[]; $GLOBALS['caps']=['edit_shop_orders']; $GLOBALS['writes']=0; $GLOBALS['transaction_writes']=0;
$GLOBALS['write_failure']=false; $GLOBALS['locked']=false; $GLOBALS['releases']=0;
class WP_Error {public function __construct(public $code,public $message,public $data=[]){} public function get_error_code(){return $this->code;}}
class WP_REST_Response {public $headers=[];public function __construct(public $data){}public function header($k,$v){$this->headers[$k]=$v;}}
function is_wp_error($v){return $v instanceof WP_Error;}
function add_action(...$a){} function add_filter(...$a){} function apply_filters($k,$v){return $v;}
function get_option($k,$d=false){return $GLOBALS['options'][$k]??$d;}
function update_option($k,$v,...$a){$GLOBALS['writes']++;if($GLOBALS['write_failure'])return false;$GLOBALS['options'][$k]=$v;return true;}
function current_user_can($c){return in_array($c,$GLOBALS['caps'],true);} function is_user_logged_in(){return !empty($GLOBALS['caps']);}
function wp_verify_nonce($v,$a){return $v==='valid';} function wp_json_encode($v){return json_encode($v);}
function wp_cache_delete(...$a){} function get_current_blog_id(){return 1;} function clean_post_cache(...$a){} function get_page_by_path($p){return null;} function do_action(...$a){}
class TestDB {public $prefix='wp_';public function prepare($q,...$a){return $q;}public function get_var($q){if(str_contains($q,'RELEASE_LOCK')){$GLOBALS['locked']=false;$GLOBALS['releases']++;return '1';}if($GLOBALS['locked'])return '0';$GLOBALS['locked']=true;return '1';}}
$GLOBALS['wpdb']=new TestDB();
class Request implements ArrayAccess {
 public function __construct(public $body=[],public $nonce='valid',public $method='PUT',public $route='/wowthai-hours/v1/reservation-stop'){}
 public function get_json_params(){return $this->body;} public function get_header($h){return $this->nonce;}
 public function get_param($k){return $this->body[$k]??null;}public function get_method(){return $this->method;}public function get_route(){return $this->route;}
 public function offsetExists($k):bool{return isset($this->body[$k]);}public function offsetGet($k):mixed{return $this->body[$k]??null;}public function offsetSet($k,$v):void{$this->body[$k]=$v;}public function offsetUnset($k):void{unset($this->body[$k]);}
}
require ABSPATH.'inc/hours.php';require ABSPATH.'inc/pickup.php';require ABSPATH.'inc/hours-api.php';
$passed=0;$failed=0;
function check($name,$ok){global $passed,$failed;if($ok)$passed++;else{$failed++;echo "FAIL: $name\n";}}
if(!is_file(ABSPATH.'inc/reservation-stops-api.php')){check('reservation stop API exists',false);exit(1);}
require ABSPATH.'inc/reservation-stops-api.php';
$today=wowthai_now()->setTime(0,0);$day=$today->modify('+1 day');$date=$day->format('Y-m-d');$other=$today->modify('+2 days')->format('Y-m-d');
$GLOBALS['options']['wowthai_weekly_hours']=array_fill(1,7,[['11:00','21:00']]);
$before=$GLOBALS['options'];$initial=wowthai_reservation_stop_read(new Request(['date'=>$date]));
check('read default open without option seeding',$initial['scope']==='open'&&$GLOBALS['options']===$before&&$GLOBALS['writes']===0);
check('operational staff may edit',$initial['can_edit']===true&&wowthai_reservation_stop_permission(new Request())===true);
$pickup=wowthai_pickup_slots_for_date($day,$today,false,false);$kitchen=wowthai_hours_ranges_for_date($day);$schema=wowthai_schema_opening_hours();
$save=['date'=>$date,'scope'=>'all','revision'=>$initial['revision']];
$saved=wowthai_reservation_stop_save(new Request($save));
check('staff saves full-day stop',!is_wp_error($saved)&&$saved['scope']==='all');
check('only stop option changed',array_keys($GLOBALS['options'])===['wowthai_weekly_hours','wowthai_reservation_stops']);
check('new reservation slots blocked',wowthai_reservation_slots($day,$today)===[]);
check('pickup unchanged',wowthai_pickup_slots_for_date($day,$today,false,false)===$pickup);
check('kitchen unchanged',wowthai_hours_ranges_for_date($day)===$kitchen&&wowthai_schema_opening_hours()===$schema);
check('other date still bookable',count(wowthai_reservation_slots(new DateTimeImmutable($other,wowthai_timezone()),$today))>0);
check('save releases lock',!$GLOBALS['locked']);
check('stale same-day writer rejected',wowthai_reservation_stop_save(new Request($save))->code==='reservation_stop_stale');
$no_op_writes=$GLOBALS['writes'];$again=wowthai_reservation_stop_save(new Request(['date'=>$date,'scope'=>'all','revision'=>$saved['revision']]));
check('identical save no new write',!is_wp_error($again)&&$GLOBALS['writes']===$no_op_writes);
$partial=wowthai_reservation_stop_save(new Request(['date'=>$date,'scope'=>'lunch','revision'=>$saved['revision']]));
$slots=wowthai_reservation_slots($day,$today);
check('lunch stop removes earlier slots',!in_array('15:30',$slots,true)&&in_array('16:00',$slots,true));
check('partial stop message describes bookings',str_contains(wowthai_reservation_stop_message($day),'Reservierungen'));
$dinner=wowthai_reservation_stop_save(new Request(['date'=>$date,'scope'=>'dinner','revision'=>$partial['revision']]));
$slots=wowthai_reservation_slots($day,$today);
check('dinner stop respects 16:00 boundary',in_array('15:30',$slots,true)&&!in_array('16:00',$slots,true));
// A request selected before the stop was saved must still be rejected by the server.
$r=new Request(['date'=>$date,'time'=>'17:00'],'valid','POST','/wowthai-operations/v1/reservations');
check('stale phone form create rejected',is_wp_error(wowthai_reservation_stop_guard(null,$r)));
$r->body['time']='12:00';check('unblocked phone slot passes to existing plugin',wowthai_reservation_stop_guard(null,$r)===null);
$r->body['time']='17:00';$r->method='PATCH';check('existing reservation actions preserved',wowthai_reservation_stop_guard(null,$r)===null);
$r->method='POST';$r->route='/wowthai-operations/v1/reservations/123';check('existing status POST not blocked',wowthai_reservation_stop_guard(null,$r)===null);
$r->route='/wowthai-operations/v1/orders/123/action';check('orders never intercepted',wowthai_reservation_stop_guard(null,$r)===null);
$public=wowthai_hours_api_for_date($day,$GLOBALS['options']['wowthai_weekly_hours'],[],wowthai_hours_api_revision());
check('public availability filters booking slots',$public['reservation_slots']===$slots);
check('public notice separate from kitchen',$public['reservation_message']!==''&&$public['ranges']===$kitchen);
check('no private stop option in availability',!isset($public['stops'])&&!isset($public['can_edit']));
$other_initial=wowthai_reservation_stop_read(new Request(['date'=>$other]));
$other_saved=wowthai_reservation_stop_save(new Request(['date'=>$other,'scope'=>'all','revision'=>$other_initial['revision']]));
$reopen=wowthai_reservation_stop_save(new Request(['date'=>$date,'scope'=>'open','revision'=>$dinner['revision']]));
check('independent day changes do not conflict',!is_wp_error($reopen)&&$reopen['scope']==='open');
check('reopening preserves other date',!wowthai_reservation_stop_blocks($day,'17:00')&&wowthai_reservation_stop_blocks(new DateTimeImmutable($other,wowthai_timezone()),'12:00'));
foreach([['date'=>'2026-02-30'],['date'=>$today->modify('-1 day')->format('Y-m-d')],['date'=>$today->modify('+91 days')->format('Y-m-d')],['date'=>[]]] as $bad)check('invalid date rejected',is_wp_error(wowthai_reservation_stop_read(new Request($bad))));
check('bad scope rejected',is_wp_error(wowthai_reservation_stop_save(new Request(['date'=>$date,'scope'=>'closed','revision'=>$reopen['revision']]))));
check('missing nonce rejected',wowthai_reservation_stop_save(new Request(['date'=>$date,'scope'=>'all','revision'=>$reopen['revision']],'bad'))->data['status']===403);
$GLOBALS['caps']=[];check('anonymous cannot edit',wowthai_reservation_stop_save(new Request($save))->data['status']===401);
$GLOBALS['caps']=['read'];check('customers cannot edit',wowthai_reservation_stop_save(new Request($save))->data['status']===403);
$GLOBALS['caps']=['edit_shop_orders'];$GLOBALS['locked']=true;check('busy writer fails safely',is_wp_error(wowthai_reservation_stop_save(new Request($save))));$GLOBALS['locked']=false;
$GLOBALS['write_failure']=true;$res=wowthai_reservation_stop_save(new Request(['date'=>$date,'scope'=>'all','revision'=>$reopen['revision']]));
check('storage failure reported',is_wp_error($res)&&$res->data['status']===503);check('failure releases lock',!$GLOBALS['locked']);$GLOBALS['write_failure']=false;
// Execute the actual guest handler with a form chosen before the stop.
function sanitize_text_field($v){return strip_tags((string)$v);}function sanitize_textarea_field($v){return strip_tags((string)$v);}function sanitize_email($v){return $v;}function wp_unslash($v){return $v;}function absint($v){return abs((int)$v);}function is_email($v){return filter_var($v,FILTER_VALIDATE_EMAIL)!==false;}
function get_transient($k){return 0;}function wp_salt($k){return 'synthetic-only';}function home_url($p=''){return 'http://fixture.invalid'.$p;}function admin_url($p=''){return 'http://fixture.invalid/wp-admin/'.$p;}
function add_query_arg($args,$value,$url=null){if($url===null){$url=$value;}else{$args=[$args=>$value];}return $url.'?'.http_build_query($args);}function wp_safe_redirect($url){$GLOBALS['redirect']=$url;throw new RuntimeException('redirected');}
function wp_insert_post($post){$GLOBALS['transaction_writes']++;throw new RuntimeException('unexpected transaction');}
require ABSPATH.'inc/reservations-front.php';
$_POST=['wowthai_reservation_nonce'=>'valid','res_consent'=>'1','res_name'=>'Synthetic guest','res_phone'=>'+43000000000','res_email'=>'','res_date'=>$other,'res_time'=>'12:00','res_party'=>'2'];
try {wowthai_handle_reservation_post();check('guest stopped before insert',false);}catch(RuntimeException $e){check('guest stopped before insert',$e->getMessage()==='redirected'&&str_contains($GLOBALS['redirect'],'res_err=stopped'));}
// Malformed creation payloads cannot bypass the guard by relying on plugin defaults.
$r=new Request(['date'=>$other],'valid','POST','/wowthai-operations/v1/reservations');
check('missing phone time rejected',is_wp_error(wowthai_reservation_stop_guard(null,$r)));
$r->body=['time'=>'12:00'];check('missing phone date rejected',is_wp_error(wowthai_reservation_stop_guard(null,$r)));
check('no guest/order writes occurred',$GLOBALS['transaction_writes']===0);
$GLOBALS['options']['wowthai_reservation_stops']='corrupt';
check('bad stored config exposed to staff',is_wp_error(wowthai_reservation_stop_read(new Request(['date'=>$date]))));
check('bad stored config fails closed for new bookings',wowthai_reservation_slots($day,$today)===[]);
echo "$passed passed, $failed failed\n";exit($failed?1:0);
