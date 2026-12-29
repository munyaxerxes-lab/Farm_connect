<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/bootstrap.php';
require_once dirname(__DIR__).'/app/auth.php';

function url(string $page='home', array $params=[]): string {
    return APP_URL.'/index.php?'.http_build_query(['page'=>$page]+$params);
}
function go(string $page='home', array $params=[]): never { header('Location: '.url($page,$params)); exit; }
function slugify(string $s): string {
    $s=iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$s) ?: $s;
    $s=strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/','-',$s),'-'));
    return $s ?: 'listing';
}
function postv(string $key, string $default=''): string { return trim((string)($_POST[$key]??$default)); }
function add_notice(PDO $pdo,int $uid,string $title,string $message,string $link=''): void {
    notify_user($pdo,$uid,$title,$message,$link);
}
function upload_product_images(PDO $pdo,int $productId): void {
    if (empty($_FILES['photos']['name'][0])) return;
    $allowed=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
    $dir=BASE_PATH.'/public/uploads/products';
    if (!is_dir($dir)) mkdir($dir,0755,true);
    $count=min(count($_FILES['photos']['name']),4);
    for($i=0;$i<$count;$i++){
        if($_FILES['photos']['error'][$i]!==UPLOAD_ERR_OK) continue;
        if($_FILES['photos']['size'][$i]>3*1024*1024) continue;
        $tmp=$_FILES['photos']['tmp_name'][$i];
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if(!isset($allowed[$mime]) || !getimagesize($tmp)) continue;
        $name=bin2hex(random_bytes(16)).'.'.$allowed[$mime];
        if(move_uploaded_file($tmp,$dir.'/'.$name)){
            // Resize large images when GD is available; keep originals safely bounded otherwise.
            if(function_exists('imagecreatefromstring') && function_exists('imagejpeg')){
                $raw=@file_get_contents($dir.'/'.$name); $im=$raw!==false?@imagecreatefromstring($raw):false;
                if($im){ $w=imagesx($im); $h=imagesy($im); $scale=min(1,1600/max($w,$h));
                    if($scale<1){$nw=max(1,(int)($w*$scale));$nh=max(1,(int)($h*$scale));$dst=imagecreatetruecolor($nw,$nh);imagecopyresampled($dst,$im,0,0,0,0,$nw,$nh,$w,$h);imagedestroy($im);$im=$dst;}
                    $optimized=pathinfo($name,PATHINFO_FILENAME).'.jpg'; imagejpeg($im,$dir.'/'.$optimized,82); imagedestroy($im); @unlink($dir.'/'.$name); $name=$optimized;
                }
            }
            $path='uploads/products/'.$name;
            $s=$pdo->prepare("INSERT INTO product_images(product_id,file_path,is_primary,sort_order) VALUES(?,?,?,?)");
            $s->execute([$productId,$path,$i===0?1:0,$i]);
        }
    }
}
function require_post(): void { if($_SERVER['REQUEST_METHOD']!=='POST') go(); verify_csrf(); }
function order_transition(string $from,string $to,string $actor): bool {
    $map=[
      'pending'=>['accepted','rejected','cancelled','expired'],
      'accepted'=>['awaiting_buyer_confirmation','cancelled'],
      'awaiting_buyer_confirmation'=>['confirmed','cancelled','expired'],
      'confirmed'=>['completed','cancelled'],
      'rejected'=>[], 'completed'=>[], 'cancelled'=>[], 'expired'=>[]
    ];
    if(!in_array($to,$map[$from]??[],true)) return false;
    if($actor==='farmer' && !in_array($to,['accepted','rejected','awaiting_buyer_confirmation','completed','cancelled'],true)) return false;
    if($actor==='consumer' && !in_array($to,['confirmed','cancelled'],true)) return false;
    return true;
}

$page=$_GET['page']??'home';
// Automatically flag stale harvest listings when no stock refresh has occurred since harvest.
try { $pdo->exec("UPDATE products SET status='flagged' WHERE status='active' AND harvest_date IS NOT NULL AND harvest_date < DATE_SUB(CURDATE(),INTERVAL 30 DAY) AND last_stock_update <= CONCAT(harvest_date,' 23:59:59')"); } catch(Throwable $ignored) {}
// Contact buttons use a lightweight GET beacon; it records the event without creating an order.
if($page==='track_contact' && $_SERVER['REQUEST_METHOD']==='GET'){
  $pid=(int)($_GET['id']??0); $type=(string)($_GET['type']??'');
  if(in_array($type,['whatsapp','call'],true)){ $q=$pdo->prepare("SELECT farmer_id FROM products WHERE id=? AND status='active'");$q->execute([$pid]);$fid=$q->fetchColumn();if($fid){$u=current_user();$pdo->prepare("INSERT INTO inquiries(product_id,farmer_id,consumer_id,inquiry_type) VALUES(?,?,?,?)")->execute([$pid,$fid,$u['id']??null,$type]);} }
  http_response_code(204); exit;
}
// Permission-controlled CSV exports.
if($page==='export' && current_user() && current_user()['role']==='admin'){
  $kind=$_GET['kind']??'orders'; $sets=[
   'orders'=>['FarmConnect-orders.csv',"SELECT order_reference,status,total_amount,created_at FROM orders ORDER BY created_at DESC"],
   'users'=>['FarmConnect-users.csv',"SELECT id,full_name,email,phone,role,status,created_at FROM users ORDER BY created_at DESC"],
   'products'=>['FarmConnect-products.csv',"SELECT id,title,price,unit,stock_quantity,status,location_region,location_city,created_at FROM products ORDER BY created_at DESC"],
   'inquiries'=>['FarmConnect-inquiries.csv',"SELECT id,product_id,farmer_id,consumer_id,inquiry_type,created_at FROM inquiries ORDER BY created_at DESC"],
   'searches'=>['FarmConnect-searches.csv',"SELECT query_text,category_id,region,city,result_count,created_at FROM search_events ORDER BY created_at DESC"]
  ];
  if(!isset($sets[$kind])){http_response_code(400);exit('Unknown report.');}
  [$filename,$query]=$sets[$kind]; header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename='.$filename);$out=fopen('php://output','w');fputcsv($out,['FarmConnect report generated',date('c')]);$stmt=$pdo->query($query);$first=$stmt->fetch(PDO::FETCH_ASSOC);fputcsv($out,array_keys($first ?: []));if($first)fputcsv($out,$first);while($row=$stmt->fetch(PDO::FETCH_ASSOC))fputcsv($out,$row);fclose($out);audit($pdo,(int)current_user()['id'],'report_export','report',null);exit;
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    require_post();
    $action=postv('action');
    try {
      switch($action){
        case 'register': register_account($pdo); break;
        case 'verify': verify_account($pdo); break;
        case 'resend': resend_otp($pdo); break;
        case 'login': login_account($pdo); break;
        case 'reset_request':
          $email=strtolower(postv('email'));
          $s=$pdo->prepare("SELECT id,full_name,email FROM users WHERE email=? AND status='active'");$s->execute([$email]);$account=$s->fetch();
          if($account){
            $cool=$pdo->prepare("SELECT id FROM password_reset_otps WHERE user_id=? AND created_at>DATE_SUB(NOW(),INTERVAL 60 SECOND) ORDER BY id DESC LIMIT 1");$cool->execute([$account['id']]);
            if(!$cool->fetchColumn()){$otp=(string)random_int(100000,999999);$pdo->prepare("INSERT INTO password_reset_otps(user_id,otp_hash,expires_at) VALUES(?,?,DATE_ADD(NOW(),INTERVAL 5 MINUTE))")->execute([$account['id'],password_hash($otp,PASSWORD_DEFAULT)]);send_otp_email($account['email'],$account['full_name'],$otp);}
          }
          flash('If an active account matches that email, a password reset code has been sent.');go('reset_password');
        case 'reset_password':
          $email=strtolower(postv('email'));$otp=postv('otp');$password=$_POST['password']??'';
          if(strlen($password)<8)throw new RuntimeException('Choose a password with at least 8 characters.');
          $s=$pdo->prepare("SELECT r.*,u.email FROM password_reset_otps r JOIN users u ON u.id=r.user_id WHERE u.email=? AND r.used_at IS NULL AND r.expires_at>NOW() ORDER BY r.id DESC LIMIT 1");$s->execute([$email]);$reset=$s->fetch();
          if(!$reset || (int)$reset['attempts']>=5 || !password_verify($otp,$reset['otp_hash'])){if($reset)$pdo->prepare("UPDATE password_reset_otps SET attempts=attempts+1 WHERE id=?")->execute([$reset['id']]);throw new RuntimeException('The reset code is invalid or expired. Request another code.');}
          $pdo->beginTransaction();$pdo->prepare("UPDATE users SET password_hash=?,failed_login_attempts=0,locked_until=NULL WHERE id=?")->execute([password_hash($password,PASSWORD_DEFAULT),$reset['user_id']]);$pdo->prepare("UPDATE password_reset_otps SET used_at=NOW() WHERE id=?")->execute([$reset['id']]);$pdo->commit();audit($pdo,(int)$reset['user_id'],'password_reset','user',(int)$reset['user_id']);flash('Password changed. You can now log in.');go('login');
        case 'logout': $_SESSION=[]; session_regenerate_id(true); flash('You have logged out.'); go(); break;
        case 'profile_save':
          $u=require_login();
          $pdo->prepare("UPDATE users SET full_name=?,phone=? WHERE id=?")->execute([postv('full_name'),postv('phone'),$u['id']]);
          if($u['role']==='farmer'){
            $pdo->prepare("UPDATE farmer_profiles SET farm_name=?,bio=?,region=?,city=?,address_line=?,whatsapp_number=?,quarter_village=?,landmark=? WHERE user_id=?")
              ->execute([postv('farm_name'),postv('bio'),postv('region'),postv('city'),postv('address_line'),postv('whatsapp_number'),postv('quarter_village'),postv('landmark'),$u['id']]);
          } else {
            $pdo->prepare("UPDATE consumer_profiles SET preferred_region=?,city=?,delivery_notes=? WHERE user_id=?")
              ->execute([postv('preferred_region'),postv('city'),postv('delivery_notes'),$u['id']]);
          }
          $_SESSION['user']['full_name']=postv('full_name'); flash('Profile updated.'); go('profile');
        case 'add_product':
          $u=require_role('farmer');
          $title=postv('title'); $price=(float)($_POST['price']??0); $stock=(int)($_POST['stock']??0); $cat=(int)($_POST['category_id']??0);
          if($title===''||$price<=0||$stock<0||$cat<1||postv('region')===''||postv('city')==='') throw new RuntimeException('Complete all required product fields. Price must be positive.');
          $base=slugify($title);$slug=$base.'-'.bin2hex(random_bytes(3));
          $s=$pdo->prepare("INSERT INTO products(farmer_id,category_id,title,slug,description,price,unit,stock_quantity,min_order_quantity,location_region,location_city,harvest_date,fulfillment_options,status,last_stock_update) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?, ?,NOW())");
          $s->execute([$u['id'],$cat,$title,$slug,postv('description'),$price,postv('unit','kg'),$stock,max(1,(int)($_POST['min_order']??1)),postv('region'),postv('city'),postv('harvest_date')?:null,implode(',',array_intersect($_POST['fulfillment']??[],['Pickup','Delivery'])) ?: 'Pickup',$stock>0?'active':'out_of_stock']);
          $pid=(int)$pdo->lastInsertId(); upload_product_images($pdo,$pid); flash('Product listing published.'); go('manage_listings');
        case 'edit_product':
          $u=require_role('farmer');$id=(int)($_POST['product_id']??0);
          $s=$pdo->prepare("UPDATE products SET title=?,description=?,price=?,stock_quantity=?,unit=?,harvest_date=?,fulfillment_options=?,is_available=?,status=CASE WHEN ?=0 THEN 'out_of_stock' WHEN ?=0 THEN 'archived' ELSE 'active' END,last_stock_update=NOW() WHERE id=? AND farmer_id=?");
          $available=isset($_POST['is_available'])?1:0;$stock=max(0,(int)$_POST['stock']);
          $s->execute([postv('title'),postv('description'),max(0,(float)$_POST['price']),$stock,postv('unit'),postv('harvest_date')?:null,implode(',',$_POST['fulfillment']??['Pickup']),$available,$stock,$available,$id,$u['id']]);
          upload_product_images($pdo,$id); flash('Listing updated.'); go('manage_listings');
        case 'delete_product':
          $u=require_role('farmer');$pdo->prepare("UPDATE products SET status='archived',is_available=0 WHERE id=? AND farmer_id=?")->execute([(int)$_POST['product_id'],$u['id']]);flash('Listing archived.');go('manage_listings');
        case 'stock_update':
          $u=require_role('farmer');$stock=max(0,(int)$_POST['stock']);$pdo->prepare("UPDATE products SET stock_quantity=?,status=IF(?=0,'out_of_stock','active'),last_stock_update=NOW() WHERE id=? AND farmer_id=?")->execute([$stock,$stock,(int)$_POST['product_id'],$u['id']]);flash('Inventory updated.');go('inventory');
        case 'place_order':
          $u=require_role('consumer');$pid=(int)$_POST['product_id'];$qty=max(1,(int)$_POST['quantity']);
          $pdo->beginTransaction();
          $s=$pdo->prepare("SELECT * FROM products WHERE id=? AND status='active' AND is_available=1 FOR UPDATE");$s->execute([$pid]);$p=$s->fetch();
          if(!$p||$qty<(int)$p['min_order_quantity']||$qty>(int)$p['stock_quantity']) throw new RuntimeException('This quantity is not currently available. Contact the farmer directly or try a smaller quantity.');
          $ref='FC-'.date('ymd').'-'.strtoupper(bin2hex(random_bytes(3)));
          $total=$qty*(float)$p['price'];
          $s=$pdo->prepare("INSERT INTO orders(order_reference,consumer_id,farmer_id,status,total_amount,buyer_note,requested_quantity,requested_unit,fulfillment_method,preferred_date,buyer_phone,expires_at) VALUES(?,?,?,'pending',?,?,?,?,?,?,?,DATE_ADD(NOW(),INTERVAL 7 DAY))");
          $s->execute([$ref,$u['id'],$p['farmer_id'],$total,postv('buyer_note'),$qty,$p['unit'],postv('fulfillment_method','pickup'),postv('preferred_date')?:null,postv('buyer_phone')]);
          $oid=(int)$pdo->lastInsertId();
          $pdo->prepare("INSERT INTO order_items(order_id,product_id,quantity,unit_price,unit_label,subtotal) VALUES(?,?,?,?,?,?)")->execute([$oid,$pid,$qty,$p['price'],$p['unit'],$total]);
          $pdo->commit(); add_notice($pdo,(int)$p['farmer_id'],'New order request',"A buyer requested {$qty} {$p['unit']} of {$p['title']}.",url('my_orders'));
          flash('Order request sent. The farmer will respond; stock is not reserved at this stage.');go('my_orders');
        case 'order_status':
          $u=require_login();$oid=(int)$_POST['order_id'];$to=postv('status');
          $s=$pdo->prepare("SELECT * FROM orders WHERE id=? AND ".($u['role']==='farmer'?'farmer_id':'consumer_id')."=?");$s->execute([$oid,$u['id']]);$o=$s->fetch();
          if(!$o||!in_array($u['role'],['farmer','consumer'],true)||!order_transition($o['status'],$to,$u['role'])) throw new RuntimeException('That order status change is not permitted.');
          $pdo->prepare("UPDATE orders SET status=?,status_note=? WHERE id=?")->execute([$to,postv('status_note'),$oid]);
          $recipient=$u['role']==='farmer'?(int)$o['consumer_id']:(int)$o['farmer_id'];
          add_notice($pdo,$recipient,'Order updated',"Order {$o['order_reference']} is now ".str_replace('_',' ',$to).'.',url($u['role']==='farmer'?'my_orders':'my_orders'));
          audit($pdo,(int)$u['id'],'order_status_changed','order',$oid);flash('Order status updated.');go('my_orders');
        case 'verification_submit':
          $u=require_role('farmer');$doc=null;
          if(!empty($_FILES['evidence']['name'])&&$_FILES['evidence']['error']===UPLOAD_ERR_OK&&$_FILES['evidence']['size']<=5*1024*1024){
            $mime=(new finfo(FILEINFO_MIME_TYPE))->file($_FILES['evidence']['tmp_name']);$ext=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'][$mime]??null;
            if($ext){$dir=BASE_PATH.'/private/verification';if(!is_dir($dir))mkdir($dir,0750,true);$name=bin2hex(random_bytes(16)).'.'.$ext;if(move_uploaded_file($_FILES['evidence']['tmp_name'],$dir.'/'.$name))$doc='private/verification/'.$name;}
          }
          $pdo->prepare("INSERT INTO farmer_verifications(farmer_id,farm_registration_no,document_path,notes) VALUES(?,?,?,?)")->execute([$u['id'],postv('registration_no'),$doc,postv('notes')]);
          $pdo->prepare("UPDATE farmer_profiles SET verification_status='pending' WHERE user_id=?")->execute([$u['id']]);$adminId=$pdo->query("SELECT id FROM users WHERE role='admin' AND status='active' ORDER BY id LIMIT 1")->fetchColumn();
          if($adminId)add_notice($pdo,(int)$adminId,'Farmer verification submitted','A farmer submitted verification information.',url('admin'));
          flash('Verification request submitted for review.');go('verification');
        case 'admin_verify':
          $u=require_role('admin');$vid=(int)$_POST['verification_id'];$decision=postv('decision');if(!in_array($decision,['approved','rejected'],true))throw new RuntimeException('Invalid decision.');
          $s=$pdo->prepare("SELECT * FROM farmer_verifications WHERE id=?");$s->execute([$vid]);$v=$s->fetch();if(!$v)throw new RuntimeException('Verification record not found.');
          $pdo->prepare("UPDATE farmer_verifications SET status=?,notes=CONCAT(COALESCE(notes,''),?),reviewed_by=?,reviewed_at=NOW() WHERE id=?")->execute([$decision,"\nAdmin: ".postv('reason'),$u['id'],$vid]);
          $pdo->prepare("UPDATE farmer_profiles SET verification_status=? WHERE user_id=?")->execute([$decision==='approved'?'verified':'rejected',$v['farmer_id']]);
          add_notice($pdo,(int)$v['farmer_id'],'Verification reviewed','Your farmer verification was '.$decision.'. '.postv('reason'));audit($pdo,(int)$u['id'],'farmer_verification_'.$decision,'verification',$vid);flash('Verification decision saved.');go('admin');
        case 'admin_user':
          $u=require_role('admin');$id=(int)$_POST['user_id'];$status=postv('status');if(!in_array($status,['active','suspended'],true))throw new RuntimeException('Invalid account status.');
          $pdo->prepare("UPDATE users SET status=? WHERE id=? AND role<>'admin'")->execute([$status,$id]);audit($pdo,(int)$u['id'],'account_'.$status,'user',$id);flash('Account status updated.');go('admin');
        case 'admin_product':
          $u=require_role('admin');$id=(int)$_POST['product_id'];$status=postv('status');if(!in_array($status,['active','flagged','archived'],true))throw new RuntimeException('Invalid listing status.');
          $pdo->prepare("UPDATE products SET status=? WHERE id=?")->execute([$status,$id]);audit($pdo,(int)$u['id'],'product_'.$status,'product',$id);flash('Product moderation saved.');go('admin');
        case 'add_category':
          require_role('admin');$name=postv('name');$pdo->prepare("INSERT INTO categories(name,slug) VALUES(?,?)")->execute([$name,slugify($name).'-'.bin2hex(random_bytes(2))]);flash('Category created.');go('admin');
        case 'location_save':
          $admin=require_role('admin');$region=postv('region');$city=postv('city');$quarter=postv('quarter_village')?:null;
          if($region===''||$city==='')throw new RuntimeException('Region and city are required.');
          $pdo->prepare("INSERT INTO locations(region,city,quarter_village) VALUES(?,?,?) ON DUPLICATE KEY UPDATE is_active=1")->execute([$region,$city,$quarter]);audit($pdo,(int)$admin['id'],'location_created','location',null);flash('Location saved.');go('admin');
        case 'location_toggle':
          $admin=require_role('admin');$id=(int)($_POST['location_id']??0);$active=(int)($_POST['is_active']??0);$pdo->prepare("UPDATE locations SET is_active=? WHERE id=?")->execute([$active?1:0,$id]);audit($pdo,(int)$admin['id'],'location_status_changed','location',$id);flash('Location updated.');go('admin');
        case 'admin_report':
          $u=require_role('admin');$rid=(int)$_POST['report_id'];$state=postv('report_status');
          if(!in_array($state,['reviewed','dismissed'],true))throw new RuntimeException('Invalid report decision.');
          $pdo->prepare("UPDATE content_reports SET status=?,reviewed_by=? WHERE id=?")->execute([$state,$u['id'],$rid]);audit($pdo,(int)$u['id'],'report_'.$state,'report',$rid);flash('Report reviewed.');go('admin');
        case 'contact_track':
          $pid=(int)($_POST['product_id']??0);$type=postv('type');
          if(in_array($type,['whatsapp','call'],true)){
            $s=$pdo->prepare("SELECT farmer_id FROM products WHERE id=? AND status='active'");$s->execute([$pid]);$fid=$s->fetchColumn();
            if($fid){$u=current_user();$pdo->prepare("INSERT INTO inquiries(product_id,farmer_id,consumer_id,inquiry_type) VALUES(?,?,?,?)")->execute([$pid,$fid,$u['id']??null,$type]);}
          }
          http_response_code(204);exit;
        case 'report':
          $u=current_user();$pdo->prepare("INSERT INTO content_reports(reporter_id,target_type,target_id,reason) VALUES(?,?,?,?)")->execute([$u['id']??null,postv('target_type'),(int)$_POST['target_id'],postv('reason')]);flash('Report submitted to moderation.');go('home');
        case 'mark_read':
          $u=require_login();$pdo->prepare("UPDATE notifications SET is_read=1 WHERE user_id=?")->execute([$u['id']]);flash('Notifications marked as read.');go('notifications');
        default: throw new RuntimeException('Unknown action.');
      }
    } catch(Throwable $ex) {
      if($pdo->inTransaction())$pdo->rollBack();
      flash($ex instanceof PDOException?'The operation could not be completed. Check the entered information and database setup.':$ex->getMessage(),'error');
      go($page);
    }
}

function header_html(string $title): void {
  $u=current_user();
  ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title><?=e($title)?> · FarmConnect</title><meta name="description" content="FarmConnect connects local farmers directly with consumers.">
  <link rel="stylesheet" href="<?=e(APP_URL)?>/assets/style.css"><script defer src="<?=e(APP_URL)?>/assets/app.js"></script></head><body>
  <header class="topbar"><a class="brand" href="<?=e(url())?>"><span class="brandmark">F</span>FarmConnect</a><nav>
  <a href="<?=e(url())?>">Marketplace</a>
  <?php if($u):?><a href="<?=e(url('dashboard'))?>">Dashboard</a><a href="<?=e(url('profile'))?>">My profile</a><a href="<?=e(url('my_orders'))?>">Orders</a><a href="<?=e(url('notifications'))?>">Notifications</a><?php if($u['role']==='farmer'):?><a href="<?=e(url('manage_listings'))?>">My listings</a><a href="<?=e(url('inquiries'))?>">Inquiries</a><a href="<?=e(url('inventory'))?>">Inventory</a><?php endif;?><?php if($u['role']==='admin'):?><a href="<?=e(url('admin'))?>">Admin</a><?php endif;?>
  <form method="post" class="navlogout"><?=csrf_field()?><input type="hidden" name="action" value="logout"><button>Log out</button></form>
  <?php else:?><a href="<?=e(url('login'))?>">Log in</a><a class="navjoin" href="<?=e(url('register'))?>">Create account</a><?php endif;?></nav></header><main class="container"><?php show_flash();
}
function footer_html(): void {?></main><footer><p>FarmConnect · Local farms, direct connections.</p><small>Payment and delivery arrangements are made directly between buyer and farmer. FarmConnect does not process payments.</small></footer></body></html><?php }
function product_card(array $p): void {
  $img=$p['image']??'';?><article class="card"><?php if($img):?><img class="product-photo" src="<?=e(APP_URL.'/'.$img)?>" alt="<?=e($p['title'])?>"><?php else:?><div class="product-icon">🌱</div><?php endif;?>
  <span class="tag"><?=e($p['category']??'Produce')?></span><h3><?=e($p['title'])?></h3><p class="price"><?=number_format((float)$p['price'])?> XAF <small>/ <?=e($p['unit'])?></small></p><p><?=e(mb_strimwidth($p['description'],0,100,'…'))?></p><p class="muted">📍 <?=e($p['location_city'])?>, <?=e($p['location_region'])?></p><a class="secondary buttonlink" href="<?=e(url('product',['slug'=>$p['slug']]))?>">View details</a></article><?php
}
header_html(ucfirst(str_replace('_',' ',$page)));
switch($page){
case 'register': ?>
<section class="auth-wrap"><h1>Create your FarmConnect account</h1><form class="panel formgrid" method="post"><?=csrf_field()?><input type="hidden" name="action" value="register">
<label>Full name<input name="full_name" required></label><label>Email address<input type="email" name="email" required></label><label>Phone number<input name="phone" required></label><label>Password (at least 8 characters)<input type="password" name="password" minlength="8" required></label>
<label>Account type<select name="role" id="role"><option value="consumer">Consumer / Buyer</option><option value="farmer">Farmer</option></select></label>
<div id="farmerFields" class="full" hidden><label>Farm / cooperative name<input name="farm_name"></label><label>Region<input name="region"></label><label>City / town<input name="city"></label></div><button class="primary full">Create account</button></form><p>Already registered? <a href="<?=e(url('login'))?>">Log in</a>.</p></section><?php break;
case 'verify': ?><section class="auth-wrap"><h1>Verify your email</h1><p>Enter the six-digit code sent to your Gmail inbox. It expires in five minutes.</p><form class="panel" method="post"><?=csrf_field()?><input type="hidden" name="action" value="verify"><label>Email<input type="email" name="email" value="<?=e($_SESSION['pending_email']??'')?>" required></label><label>Verification code<input name="otp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required></label><button class="primary">Verify account</button></form><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="resend"><input type="hidden" name="email" value="<?=e($_SESSION['pending_email']??'')?>"><button class="secondary">Resend code</button></form></section><?php break;
case 'login': ?><section class="auth-wrap"><h1>Welcome back</h1><form class="panel" method="post"><?=csrf_field()?><input type="hidden" name="action" value="login"><label>Email or phone<input name="email" required></label><label>Password<input type="password" name="password" required></label><button class="primary">Log in</button></form><p><a href="<?=e(url('reset_password'))?>">Forgot your password?</a></p><p>New to FarmConnect? <a href="<?=e(url('register'))?>">Create an account</a>.</p></section><?php break;
case 'reset_password':
?><section class="auth-wrap"><h1>Reset your password</h1><form class="panel" method="post"><?=csrf_field()?><input type="hidden" name="action" value="reset_request"><label>Account email<input type="email" name="email" required></label><button class="secondary">Send reset code</button></form><form class="panel" method="post"><?=csrf_field()?><input type="hidden" name="action" value="reset_password"><label>Email<input type="email" name="email" required></label><label>Six-digit reset code<input name="otp" pattern="[0-9]{6}" maxlength="6" required></label><label>New password<input type="password" name="password" minlength="8" required></label><button class="primary">Change password</button></form><p><a href="<?=e(url('login'))?>">Back to login</a></p></section><?php break;
case 'dashboard':
$u=require_login();?><section class="pagehead"><p class="eyebrow">YOUR FARMCONNECT SPACE</p><h1>Hello, <?=e($u['full_name'])?></h1><p class="muted"><?=e(ucfirst($u['role']))?> account</p></section>
<div class="quicklinks"><?php if($u['role']==='farmer'):?><a href="<?=e(url('add_product'))?>">＋ Add product</a><a href="<?=e(url('manage_listings'))?>">Manage listings</a><a href="<?=e(url('inquiries'))?>">Buyer inquiries</a><a href="<?=e(url('inventory'))?>">Inventory</a><a href="<?=e(url('verification'))?>">Verification</a><?php elseif($u['role']==='consumer'):?><a href="<?=e(url())?>">Browse marketplace</a><a href="<?=e(url('my_orders'))?>">My order requests</a><?php else:?><a href="<?=e(url('admin'))?>">Administration</a><?php endif;?></div>
<?php if($u['role']==='farmer'){$s=$pdo->prepare("SELECT COUNT(*) total,SUM(status='active') active FROM products WHERE farmer_id=?");$s->execute([$u['id']]);$stats=$s->fetch();$s=$pdo->prepare("SELECT COUNT(*) FROM orders WHERE farmer_id=? AND status='pending'");$s->execute([$u['id']]);$pending=$s->fetchColumn();?><div class="stats"><div><b><?=$stats['total']??0?></b><span>Total listings</span></div><div><b><?=$stats['active']??0?></b><span>Active listings</span></div><div><b><?=$pending?></b><span>Pending requests</span></div></div><?php }elseif($u['role']==='admin'){$stats=$pdo->query("SELECT (SELECT COUNT(*) FROM users) users,(SELECT COUNT(*) FROM products WHERE status='active') listings,(SELECT COUNT(*) FROM orders) orders,(SELECT COUNT(*) FROM content_reports WHERE status='open') reports")->fetch();?><div class="stats"><?php foreach(['users'=>'Users','listings'=>'Active listings','orders'=>'Orders','reports'=>'Open reports'] as $k=>$v):?><div><b><?=number_format((int)$stats[$k])?></b><span><?=$v?></span></div><?php endforeach;?></div><?php }else{?><p>Discover fresh products from local farmers and follow your order requests here.</p><?php } ?><?php break;
case 'profile':
$u=require_login();$s=$pdo->prepare("SELECT * FROM users WHERE id=?");$s->execute([$u['id']]);$profile=$s->fetch();?><h1>My profile</h1><form class="panel formgrid" method="post"><?=csrf_field()?><input type="hidden" name="action" value="profile_save"><label>Full name<input name="full_name" value="<?=e($profile['full_name'])?>" required></label><label>Phone<input name="phone" value="<?=e($profile['phone'])?>" required></label><label>Email<input value="<?=e($profile['email'])?>" disabled></label>
<?php if($u['role']==='farmer'):$s=$pdo->prepare("SELECT * FROM farmer_profiles WHERE user_id=?");$s->execute([$u['id']]);$f=$s->fetch()?:[];?><label>Farm name<input name="farm_name" value="<?=e($f['farm_name']??'')?>"></label><label>Region<input name="region" value="<?=e($f['region']??'')?>"></label><label>City / town<input name="city" value="<?=e($f['city']??'')?>"></label><label>Quarter / village<input name="quarter_village" value="<?=e($f['quarter_village']??'')?>"></label><label>Landmark<input name="landmark" value="<?=e($f['landmark']??'')?>"></label><label>WhatsApp number<input name="whatsapp_number" value="<?=e($f['whatsapp_number']??'')?>"></label><label class="full">Farm address<input name="address_line" value="<?=e($f['address_line']??'')?>"></label><label class="full">Farm description<textarea name="bio"><?=e($f['bio']??'')?></textarea></label>
<?php else:$s=$pdo->prepare("SELECT * FROM consumer_profiles WHERE user_id=?");$s->execute([$u['id']]);$f=$s->fetch()?:[];?><label>Preferred region<input name="preferred_region" value="<?=e($f['preferred_region']??'')?>"></label><label>City<input name="city" value="<?=e($f['city']??'')?>"></label><label class="full">Delivery notes<textarea name="delivery_notes"><?=e($f['delivery_notes']??'')?></textarea></label><?php endif;?><button class="primary full">Save profile</button></form><?php break;
case 'add_product':
require_role('farmer');$cats=$pdo->query("SELECT * FROM categories WHERE is_active=1 ORDER BY name")->fetchAll();?><h1>Add a product</h1><form class="panel formgrid" method="post" enctype="multipart/form-data"><?=csrf_field()?><input type="hidden" name="action" value="add_product"><label>Product title<input name="title" required></label><label>Category<select name="category_id" required><?php foreach($cats as $c):?><option value="<?=$c['id']?>"><?=e($c['name'])?></option><?php endforeach;?></select></label><label class="full">Description / quality notes<textarea name="description" required></textarea></label><label>Unit price (XAF)<input type="number" name="price" min="1" required></label><label>Unit (kg, bag, crate...)<input name="unit" value="kg" required></label><label>Available stock<input type="number" name="stock" min="0" value="1" required></label><label>Minimum order quantity<input type="number" name="min_order" min="1" value="1"></label><label>Region<input name="region" required></label><label>City / town<input name="city" required></label><label>Harvest / availability date<input type="date" name="harvest_date"></label><fieldset class="full"><legend>Fulfillment options</legend><label class="check"><input type="checkbox" name="fulfillment[]" value="Pickup" checked> Pickup</label><label class="check"><input type="checkbox" name="fulfillment[]" value="Delivery"> Delivery (arranged directly)</label></fieldset><label class="full">Photos (1–4; JPG, PNG or WEBP; max 3MB each)<input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple></label><button class="primary full">Publish listing</button></form><?php break;
case 'manage_listings':
$u=require_role('farmer');$s=$pdo->prepare("SELECT p.*,c.name category FROM products p JOIN categories c ON c.id=p.category_id WHERE p.farmer_id=? ORDER BY p.created_at DESC");$s->execute([$u['id']]);?><h1>Manage your listings</h1><p><a class="primary buttonlink" href="<?=e(url('add_product'))?>">＋ Add product</a></p><?php foreach($s->fetchAll() as $p):?><article class="panel"><div class="rowbetween"><div><h3><?=e($p['title'])?></h3><p><?=number_format((float)$p['price'])?> XAF / <?=e($p['unit'])?> · Stock <?=intval($p['stock_quantity'])?> · <?=e($p['status'])?></p><a href="<?=e(url('product',['slug'=>$p['slug']]))?>">Open public product page</a></div></div><form method="post" enctype="multipart/form-data" class="formgrid compact"><?=csrf_field()?><input type="hidden" name="action" value="edit_product"><input type="hidden" name="product_id" value="<?=$p['id']?>"><label>Title<input name="title" value="<?=e($p['title'])?>" required></label><label>Price (XAF)<input name="price" type="number" min="1" value="<?=e((string)$p['price'])?>" required></label><label>Stock<input name="stock" type="number" min="0" value="<?=$p['stock_quantity']?>" required></label><label>Unit<input name="unit" value="<?=e($p['unit'])?>"></label><label>Harvest date<input type="date" name="harvest_date" value="<?=e($p['harvest_date']??'')?>"></label><label class="full">Description<textarea name="description"><?=e($p['description'])?></textarea></label><label class="check"><input type="checkbox" name="is_available" <?=$p['is_available']?'checked':''?>> Listing visible</label><label>New photos<input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple></label><button class="primary">Save changes</button></form><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="delete_product"><input type="hidden" name="product_id" value="<?=$p['id']?>"><button class="danger">Archive listing</button></form></article><?php endforeach;?><?php break;
case 'inventory':
$u=require_role('farmer');$s=$pdo->prepare("SELECT id,title,stock_quantity,status FROM products WHERE farmer_id=? AND status<>'archived'");$s->execute([$u['id']]);?><h1>Inventory management</h1><?php foreach($s->fetchAll() as $p):?><form class="panel inlineform" method="post"><?=csrf_field()?><input type="hidden" name="action" value="stock_update"><input type="hidden" name="product_id" value="<?=$p['id']?>"><b><?=e($p['title'])?></b><span><?=e($p['status'])?></span><label>Stock <input type="number" min="0" name="stock" value="<?=$p['stock_quantity']?>"></label><button class="secondary">Update stock</button></form><?php endforeach;?><?php break;
case 'product':
$slug=trim($_GET['slug']??'');$s=$pdo->prepare("SELECT p.*,c.name category,u.full_name,u.phone,f.farm_name,f.whatsapp_number,f.verification_status,f.quarter_village,f.landmark,(SELECT file_path FROM product_images WHERE product_id=p.id AND is_primary=1 LIMIT 1) image FROM products p JOIN users u ON u.id=p.farmer_id LEFT JOIN farmer_profiles f ON f.user_id=u.id JOIN categories c ON c.id=p.category_id WHERE p.slug=? AND p.status='active' AND p.is_available=1");$s->execute([$slug]);$p=$s->fetch();if(!$p){echo '<h1>Product not available</h1>';break;}$pdo->prepare("UPDATE products SET views_count=views_count+1 WHERE id=?")->execute([$p['id']]);$u=current_user();?><article class="product-detail"><?php if($p['image']):?><img class="detail-photo" src="<?=e(APP_URL.'/'.$p['image'])?>" alt="<?=e($p['title'])?>"><?php else:?><div class="detail-placeholder">🌿</div><?php endif;?><div><span class="tag"><?=e($p['category'])?></span><h1><?=e($p['title'])?></h1><p><?=nl2br(e($p['description']))?></p><h2 class="price"><?=number_format((float)$p['price'])?> XAF / <?=e($p['unit'])?></h2><p>Stock: <?=intval($p['stock_quantity'])?> · Harvest: <?=e($p['harvest_date']?:'Not specified')?></p><p>Farmer: <?=e($p['farm_name']?:$p['full_name'])?> <span class="tag"><?=e($p['verification_status']??'unverified')?></span></p><p>Location: <?=e($p['location_city'])?>, <?=e($p['location_region'])?> <?=e($p['quarter_village']??'')?> <?=e($p['landmark']??'')?></p><p>Fulfillment: <?=e($p['fulfillment_options'])?></p><p><button type="button" class="secondary" onclick="if(navigator.share){navigator.share({title:<?=json_encode($p['title'])?>,url:location.href})}else{navigator.clipboard.writeText(location.href);this.textContent='Link copied'}">Share product</button></p>
<?php if($p['whatsapp_number']):?><a class="primary buttonlink" target="_blank" rel="noopener" href="https://wa.me/<?=e(preg_replace('/\D/','',$p['whatsapp_number']))?>?text=<?=rawurlencode('Hello, I am interested in '.$p['title'])?>" onclick="fetch('<?=e(url('track_contact'))?>&id=<?=(int)$p['id']?>&type=whatsapp',{credentials:'same-origin'}).catch(()=>{})">Contact on WhatsApp</a><?php endif;?><a class="secondary buttonlink" href="tel:<?=e($p['phone'])?>" onclick="fetch('<?=e(url('track_contact'))?>&id=<?=(int)$p['id']?>&type=call',{credentials:'same-origin'}).catch(()=>{})">Call farmer</a>
<?php if($u&&$u['role']==='consumer'):?><form class="panel" method="post"><?=csrf_field()?><input type="hidden" name="action" value="place_order"><input type="hidden" name="product_id" value="<?=$p['id']?>"><label>Quantity<input type="number" name="quantity" min="1" max="<?=$p['stock_quantity']?>" value="1" required></label><label>Your phone<input name="buyer_phone" value="<?=e($u['phone']??'')?>"></label><label>Pickup or delivery<select name="fulfillment_method"><option value="pickup">Pickup</option><option value="delivery">Delivery (arrange with farmer)</option></select></label><label>Preferred date<input type="date" name="preferred_date" min="<?=date('Y-m-d')?>"></label><label>Message<textarea name="buyer_note"></textarea></label><button class="primary">Send order request</button></form><?php elseif(!$u):?><p><a href="<?=e(url('login'))?>">Log in as a consumer</a> to request an order.</p><?php endif;?>
<form method="post" class="reportform"><?=csrf_field()?><input type="hidden" name="action" value="report"><input type="hidden" name="target_type" value="product"><input type="hidden" name="target_id" value="<?=$p['id']?>"><input name="reason" placeholder="Report a problem with this listing" required><button class="textbutton">Report listing</button></form></div></article><?php break;
case 'my_orders':
$u=require_login();$field=$u['role']==='farmer'?'farmer_id':'consumer_id';$s=$pdo->prepare("SELECT o.*,u.full_name other_name,oi.product_id,oi.quantity,oi.unit_label,pr.title FROM orders o JOIN users u ON u.id=".($u['role']==='farmer'?'o.consumer_id':'o.farmer_id')." JOIN order_items oi ON oi.order_id=o.id JOIN products pr ON pr.id=oi.product_id WHERE o.$field=? ORDER BY o.created_at DESC");$s->execute([$u['id']]);?><h1><?= $u['role']==='farmer'?'Incoming orders':'My order requests'?></h1><?php foreach($s->fetchAll() as $o):?><article class="panel"><h3><?=e($o['order_reference'])?> · <?=e($o['title'])?></h3><p><?=intval($o['quantity'])?> <?=e($o['unit_label'])?> · <?=number_format((float)$o['total_amount'])?> XAF</p><p><?= $u['role']==='farmer'?'Buyer: ':'Farmer: '?><?=e($o['other_name'])?> · Status: <b><?=e(str_replace('_',' ',$o['status']))?></b></p><p>Fulfillment: <?=e($o['fulfillment_method'])?> · Preferred date: <?=e($o['preferred_date']??'Not specified')?></p><p><?=e($o['buyer_note']??'')?></p><form method="post" class="inlineform"><?=csrf_field()?><input type="hidden" name="action" value="order_status"><input type="hidden" name="order_id" value="<?=$o['id']?>"><select name="status"><?php $choices=$u['role']==='farmer'?['accepted','rejected','awaiting_buyer_confirmation','completed','cancelled']:['confirmed','cancelled'];foreach($choices as $choice):?><option value="<?=$choice?>"><?=ucwords(str_replace('_',' ',$choice))?></option><?php endforeach;?></select><input name="status_note" placeholder="Optional note"><button class="secondary">Update order</button></form></article><?php endforeach;?><?php break;
case 'inquiries':
$u=require_role('farmer');$s=$pdo->prepare("SELECT i.*,p.title,u.full_name buyer FROM inquiries i JOIN products p ON p.id=i.product_id LEFT JOIN users u ON u.id=i.consumer_id WHERE i.farmer_id=? ORDER BY i.created_at DESC LIMIT 100");$s->execute([$u['id']]);?><h1>Buyer inquiries</h1><?php foreach($s->fetchAll() as $i):?><div class="panel"><b><?=e($i['title'])?></b> · <?=e($i['inquiry_type'])?> · <?=e($i['buyer']??'Guest visitor')?> · <?=e($i['created_at'])?></div><?php endforeach;?><?php break;
case 'verification':
$u=require_role('farmer');$s=$pdo->prepare("SELECT * FROM farmer_profiles WHERE user_id=?");$s->execute([$u['id']]);$f=$s->fetch();$s=$pdo->prepare("SELECT * FROM farmer_verifications WHERE farmer_id=? ORDER BY created_at DESC");$s->execute([$u['id']]);?><h1>Farmer verification</h1><p>Current status: <b><?=e($f['verification_status']??'unverified')?></b></p><form class="panel" method="post" enctype="multipart/form-data"><?=csrf_field()?><input type="hidden" name="action" value="verification_submit"><label>Farm registration / cooperative number<input name="registration_no"></label><label>Supporting evidence (PDF/JPG/PNG, max 5MB)<input type="file" name="evidence" accept="application/pdf,image/jpeg,image/png"></label><label>Notes<textarea name="notes"></textarea></label><button class="primary">Submit for review</button></form><?php foreach($s->fetchAll() as $v):?><p>Submission <?=e($v['created_at'])?> — <?=e($v['status'])?></p><?php endforeach;?><?php break;
case 'notifications':
$u=require_login();$s=$pdo->prepare("SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC");$s->execute([$u['id']]);?><div class="rowbetween"><h1>Notifications</h1><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="mark_read"><button class="secondary">Mark all read</button></form></div><?php foreach($s->fetchAll() as $n):?><div class="panel <?=$n['is_read']?'':'unread'?>"><b><?=e($n['title'])?></b><p><?=e($n['message'])?></p><small><?=e($n['created_at'])?></small></div><?php endforeach;?><?php break;
case 'admin':
$u=require_role('admin');?><h1>Administration & moderation</h1><div class="quicklinks"><a href="#users">Users</a><a href="#verifications">Farmer verification</a><a href="#products">Listings</a><a href="#categories">Categories</a><a href="#reports">Reports</a><a href="#analytics">Analytics</a><a href="#locations">Locations</a><a href="#exports">Exports</a></div>
<h2 id="users">User management</h2><?php foreach($pdo->query("SELECT id,full_name,email,role,status FROM users ORDER BY created_at DESC LIMIT 150") as $a):?><div class="panel inlineform"><b><?=e($a['full_name'])?></b><span><?=e($a['email'])?> · <?=e($a['role'])?> · <?=e($a['status'])?></span><?php if($a['role']!=='admin'):?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="admin_user"><input type="hidden" name="user_id" value="<?=$a['id']?>"><select name="status"><option value="active">Active</option><option value="suspended">Suspended</option></select><button class="secondary">Save</button></form><?php endif;?></div><?php endforeach;?>
<h2 id="verifications">Farmer verification queue</h2><?php foreach($pdo->query("SELECT v.*,u.full_name,u.email FROM farmer_verifications v JOIN users u ON u.id=v.farmer_id WHERE v.status='pending' ORDER BY v.created_at") as $v):?><div class="panel"><b><?=e($v['full_name'])?></b> · <?=e($v['email'])?> · <?=e($v['farm_registration_no']??'No registration number')?><form method="post" class="inlineform"><?=csrf_field()?><input type="hidden" name="action" value="admin_verify"><input type="hidden" name="verification_id" value="<?=$v['id']?>"><input name="reason" placeholder="Decision note"><button name="decision" value="approved" class="primary">Approve</button><button name="decision" value="rejected" class="danger">Reject</button></form></div><?php endforeach;?>
<h2 id="products">Product moderation</h2><?php foreach($pdo->query("SELECT p.id,p.title,p.status,u.full_name FROM products p JOIN users u ON u.id=p.farmer_id ORDER BY p.created_at DESC LIMIT 100") as $p):?><div class="panel inlineform"><b><?=e($p['title'])?></b><span><?=e($p['full_name'])?> · <?=e($p['status'])?></span><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="admin_product"><input type="hidden" name="product_id" value="<?=$p['id']?>"><select name="status"><option value="active">Active</option><option value="flagged">Flagged</option><option value="archived">Archived</option></select><button class="secondary">Apply</button></form></div><?php endforeach;?>
<h2 id="categories">Categories</h2><form class="panel inlineform" method="post"><?=csrf_field()?><input type="hidden" name="action" value="add_category"><input name="name" placeholder="New category name" required><button class="primary">Add category</button></form>
<h2 id="reports">Open user reports</h2><?php foreach($pdo->query("SELECT * FROM content_reports WHERE status='open' ORDER BY created_at DESC") as $r):?><div class="panel">#<?=$r['id']?> · <?=e($r['target_type'])?> #<?=$r['target_id']?> · <?=e($r['reason'])?><form method="post" class="inlineform"><?=csrf_field()?><input type="hidden" name="action" value="admin_report"><input type="hidden" name="report_id" value="<?=$r['id']?>"><button class="secondary" name="report_status" value="reviewed">Mark reviewed</button><button class="danger" name="report_status" value="dismissed">Dismiss</button></form></div><?php endforeach;?>
<h2 id="locations">Location directory</h2><form class="panel formgrid" method="post"><?=csrf_field()?><input type="hidden" name="action" value="location_save"><label>Region<input name="region" required></label><label>City / town<input name="city" required></label><label>Quarter / village (optional)<input name="quarter_village"></label><button class="primary">Add location</button></form><?php foreach($pdo->query("SELECT * FROM locations ORDER BY region,city,quarter_village") as $loc):?><form class="panel inlineform" method="post"><?=csrf_field()?><input type="hidden" name="action" value="location_toggle"><input type="hidden" name="location_id" value="<?=$loc['id']?>"><b><?=e($loc['region'])?> · <?=e($loc['city'])?> <?=e($loc['quarter_village']??'')?></b><span><?= $loc['is_active']?'Active':'Inactive' ?></span><input type="hidden" name="is_active" value="<?=$loc['is_active']?0:1?>"><button class="secondary"><?=$loc['is_active']?'Deactivate':'Activate'?></button></form><?php endforeach;?>
<h2 id="exports">Downloadable reports</h2><div class="quicklinks"><?php foreach(['orders'=>'Orders','users'=>'Users','products'=>'Products','inquiries'=>'Contact inquiries','searches'=>'Search analytics'] as $key=>$label):?><a href="<?=e(url('export',['kind'=>$key]))?>">Download <?=$label?> CSV</a><?php endforeach;?></div>
<h2 id="analytics">Platform analytics</h2><?php $stats=$pdo->query("SELECT (SELECT COUNT(*) FROM users WHERE role='farmer') farmers,(SELECT COUNT(*) FROM products WHERE status='active') listings,(SELECT COUNT(*) FROM inquiries) inquiries,(SELECT COUNT(*) FROM orders) orders,(SELECT COUNT(*) FROM products) all_products,(SELECT COUNT(*) FROM search_events) searches,(SELECT COALESCE(SUM(views_count),0) FROM products) views")->fetch();?><div class="stats"><?php foreach(['farmers'=>'Farmers','listings'=>'Active listings','inquiries'=>'Contact events','orders'=>'Order requests'] as $k=>$label):?><div><b><?=number_format((int)$stats[$k])?></b><span><?=$label?></span></div><?php endforeach;?></div><?php break;
case 'track_contact':
http_response_code(405); echo 'Method not allowed'; footer_html(); exit;
default:
$q=trim($_GET['q']??'');$region=trim($_GET['region']??'');$city=trim($_GET['city']??'');$min=$_GET['min_price']??'';$max=$_GET['max_price']??'';$cat=(int)($_GET['category']??0);
$sql="SELECT p.*,c.name category,(SELECT file_path FROM product_images pi WHERE pi.product_id=p.id AND pi.is_primary=1 LIMIT 1) image FROM products p JOIN categories c ON c.id=p.category_id WHERE p.status='active' AND p.is_available=1 AND p.stock_quantity>0";$args=[];
if($q!==''){$sql.=" AND (p.title LIKE ? OR p.description LIKE ?)";$args[]="%$q%";$args[]="%$q%";}
if($region!==''){$sql.=" AND p.location_region LIKE ?";$args[]="%$region%";}if($city!==''){$sql.=" AND p.location_city LIKE ?";$args[]="%$city%";}if($cat){$sql.=" AND p.category_id=?";$args[]=$cat;}if($min!==''){$sql.=" AND p.price>=?";$args[]=(float)$min;}if($max!==''){$sql.=" AND p.price<=?";$args[]=(float)$max;}
$sql.=" ORDER BY p.created_at DESC";$s=$pdo->prepare($sql);$s->execute($args);$products=$s->fetchAll();try{$u=current_user();$pdo->prepare("INSERT INTO search_events(query_text,category_id,region,city,result_count,visitor_user_id) VALUES(?,?,?,?,?,?)")->execute([$q?:null,$cat?:null,$region?:null,$city?:null,count($products),$u['id']??null]);}catch(Throwable $ignored){}$cats=$pdo->query("SELECT * FROM categories WHERE is_active=1 ORDER BY name")->fetchAll();?>
<section class="hero"><div><p class="eyebrow">FROM LOCAL FARMS TO YOUR TABLE</p><h1>Fresh produce.<br><em>Closer to home.</em></h1><p>Discover local farmers, explore fresh produce and connect directly with the people who grow your food.</p><a class="primary buttonlink" href="<?=e(url('register'))?>">Join FarmConnect</a></div><div class="hero-art">🌽<span>🥬</span><b>🍅</b></div></section>
<form class="filters" method="get"><input type="hidden" name="page" value="home"><input name="q" placeholder="Search crops or products" value="<?=e($q)?>"><select name="category"><option value="0">All categories</option><?php foreach($cats as $c):?><option value="<?=$c['id']?>" <?=$cat===(int)$c['id']?'selected':''?>><?=e($c['name'])?></option><?php endforeach;?></select><input name="region" placeholder="Region" value="<?=e($region)?>"><input name="city" placeholder="City / quarter" value="<?=e($city)?>"><input name="min_price" type="number" min="0" placeholder="Min XAF" value="<?=e((string)$min)?>"><input name="max_price" type="number" min="0" placeholder="Max XAF" value="<?=e((string)$max)?>"><button class="primary">Search</button></form>
<div class="rowbetween"><div><p class="eyebrow">THE MARKETPLACE</p><h2>Available from local farmers</h2></div><span class="muted"><?=count($products)?> listing(s)</span></div><div class="cards"><?php foreach($products as $p)product_card($p);if(!$products)echo '<p>No listings match your search. Try another crop, region or price range.</p>';?></div>
<?php }
footer_html();
