<?php
function register_account(PDO $pdo): void {
    verify_csrf();
    $name=trim($_POST['full_name'] ?? ''); $email=strtolower(trim($_POST['email'] ?? ''));
    $phone=trim($_POST['phone'] ?? ''); $password=$_POST['password'] ?? '';
    $role=$_POST['role'] ?? 'consumer';
    if ($name==='' || !filter_var($email,FILTER_VALIDATE_EMAIL) || $phone==='' || strlen($password)<8 || !in_array($role,['consumer','farmer'],true)) {
        flash('Complete all fields. Password must contain at least 8 characters.','error'); redirect('register');
    }
    $check=$pdo->prepare("SELECT id FROM users WHERE email=?"); $check->execute([$email]);
    if ($check->fetch()) { flash('An account with this email already exists.','error'); redirect('register'); }
    $otp=(string)random_int(100000,999999);
    $hash=password_hash($password,PASSWORD_DEFAULT);
    $pdo->beginTransaction();
    try {
        $s=$pdo->prepare("INSERT INTO users(full_name,email,phone,password_hash,role,status,verification_otp,otp_expires_at) VALUES(?,?,?,?,?,'pending',?,DATE_ADD(NOW(),INTERVAL 5 MINUTE))");
        $s->execute([$name,$email,$phone,$hash,$role,password_hash($otp,PASSWORD_DEFAULT)]);
        $id=(int)$pdo->lastInsertId();
        if ($role==='farmer') {
            $farm=trim($_POST['farm_name'] ?? '') ?: ($name."'s Farm");
            $region=trim($_POST['region'] ?? '') ?: 'Not specified'; $city=trim($_POST['city'] ?? '') ?: 'Not specified';
            $p=$pdo->prepare("INSERT INTO farmer_profiles(user_id,farm_name,region,city) VALUES(?,?,?,?)");
            $p->execute([$id,$farm,$region,$city]);
        } else {
            $pdo->prepare("INSERT INTO consumer_profiles(user_id) VALUES(?)")->execute([$id]);
        }
        $pdo->commit();
    } catch(Throwable $e) { $pdo->rollBack(); throw $e; }
    if (!send_otp_email($email,$name,$otp)) {
        flash('Account created but the email could not be sent. Check Gmail SMTP settings, then request a new code.','error');
    } else flash('A verification code has been sent to your email.');
    $_SESSION['pending_email']=$email; redirect('verify');
}
function verify_account(PDO $pdo): void {
    verify_csrf(); $email=strtolower(trim($_POST['email'] ?? $_SESSION['pending_email'] ?? '')); $otp=trim($_POST['otp'] ?? '');
    $s=$pdo->prepare("SELECT * FROM users WHERE email=? AND status='pending'"); $s->execute([$email]); $u=$s->fetch();
    if (!$u || !$u['verification_otp'] || !$u['otp_expires_at'] || strtotime($u['otp_expires_at'])<time() || (int)$u['otp_attempts']>=5 || !password_verify($otp,$u['verification_otp'])) {
        if($u) $pdo->prepare("UPDATE users SET otp_attempts=otp_attempts+1 WHERE id=?")->execute([$u['id']]);
        flash('The code is invalid, expired or has reached its attempt limit. Request a new code.','error'); $_SESSION['pending_email']=$email; redirect('verify');
    }
    $pdo->prepare("UPDATE users SET status='active',email_verified_at=NOW(),verification_otp=NULL,otp_expires_at=NULL,otp_attempts=0 WHERE id=?")->execute([$u['id']]);
    audit($pdo,(int)$u['id'],'email_verified','user',(int)$u['id']);
    flash('Email verified. You can now log in.'); unset($_SESSION['pending_email']); redirect('login');
}
function resend_otp(PDO $pdo): void {
    verify_csrf(); $email=strtolower(trim($_POST['email'] ?? $_SESSION['pending_email'] ?? ''));
    $s=$pdo->prepare("SELECT * FROM users WHERE email=? AND status='pending'"); $s->execute([$email]); $u=$s->fetch();
    if (!$u) { flash('If the account is pending, a new code will be sent.'); redirect('verify'); }
    if (!empty($u['otp_expires_at']) && strtotime($u['otp_expires_at'])>time()-240) { flash('Please wait before requesting another code.','error'); redirect('verify'); }
    $otp=(string)random_int(100000,999999);
    $pdo->prepare("UPDATE users SET verification_otp=?,otp_expires_at=DATE_ADD(NOW(),INTERVAL 5 MINUTE),otp_attempts=0 WHERE id=?")->execute([password_hash($otp,PASSWORD_DEFAULT),$u['id']]);
    if (send_otp_email($email,$u['full_name'],$otp)) flash('A new code has been sent.');
    else flash('Email delivery failed. Check SMTP configuration.','error');
    $_SESSION['pending_email']=$email; redirect('verify');
}
function login_account(PDO $pdo): void {
    verify_csrf(); $email=strtolower(trim($_POST['email'] ?? '')); $password=$_POST['password'] ?? '';
    $s=$pdo->prepare("SELECT * FROM users WHERE email=? OR phone=? LIMIT 1"); $s->execute([$email,$email]); $u=$s->fetch();
    if ($u && !empty($u['locked_until']) && strtotime($u['locked_until']) > time()) {
        flash('Too many failed attempts. Try again later.','error'); redirect('login');
    }
    if (!$u || !password_verify($password,$u['password_hash'])) {
        if($u){
            $attempts=(int)$u['failed_login_attempts']+1;
            $lock=$attempts>=5 ? date('Y-m-d H:i:s',time()+900) : null;
            $pdo->prepare("UPDATE users SET failed_login_attempts=?,locked_until=? WHERE id=?")->execute([$attempts,$lock,$u['id']]);
            audit($pdo,(int)$u['id'],'login_failed','user',(int)$u['id'],'denied');
        }
        flash('Invalid email/phone or password.','error'); redirect('login');
    }
    $pdo->prepare("UPDATE users SET failed_login_attempts=0,locked_until=NULL WHERE id=?")->execute([$u['id']]);
    if ($u['status']==='suspended') { flash('This account is suspended. Contact support.','error'); redirect('login'); }
    if ($u['status']!=='active') { $_SESSION['pending_email']=$u['email']; flash('Verify your email before logging in.','error'); redirect('verify'); }
    session_regenerate_id(true);
    $_SESSION['user']=['id'=>(int)$u['id'],'full_name'=>$u['full_name'],'email'=>$u['email'],'role'=>$u['role']];
    audit($pdo,(int)$u['id'],'login','user',(int)$u['id']); redirect('dashboard');
}
