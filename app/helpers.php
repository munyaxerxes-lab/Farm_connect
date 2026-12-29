<?php
function e(?string $value): string { return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8'); }
function redirect(string $page): never { header('Location: '.APP_URL.'/index.php?page='.urlencode($page)); exit; }
function flash(string $message, string $type='success'): void { $_SESSION['flash']=['message'=>$message,'type'=>$type]; }
function show_flash(): void {
    if (!empty($_SESSION['flash'])) {
        $f=$_SESSION['flash']; echo '<div class="alert '.e($f['type']).'">'.e($f['message']).'</div>'; unset($_SESSION['flash']);
    }
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="'.e($_SESSION['csrf']).'">'; }
function verify_csrf(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) { http_response_code(419); exit('Invalid request token. Refresh and try again.'); }
}
function current_user(): ?array { return $_SESSION['user'] ?? null; }
function require_login(): array { $u=current_user(); if (!$u) { flash('Please log in first.','error'); redirect('login'); } return $u; }
function require_role(string ...$roles): array {
    $u=require_login(); if (!in_array($u['role'],$roles,true)) { http_response_code(403); exit('Access denied.'); } return $u;
}
function notify_user(PDO $pdo,int $userId,string $title,string $message,string $url=''): void {
    $s=$pdo->prepare("INSERT INTO notifications(user_id,title,message,link_url) VALUES(?,?,?,?)");
    $s->execute([$userId,$title,$message,$url ?: null]);
}
function audit(PDO $pdo,?int $actor,string $action,?string $target=null,?int $targetId=null,string $outcome='success'): void {
    $s=$pdo->prepare("INSERT INTO audit_logs(actor_id,action,target_type,target_id,outcome,ip_address) VALUES(?,?,?,?,?,?)");
    $s->execute([$actor,$action,$target,$targetId,$outcome,$_SERVER['REMOTE_ADDR'] ?? null]);
}
