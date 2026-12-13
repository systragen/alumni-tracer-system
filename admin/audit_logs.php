<?php // admin/audit_logs.php
session_start(); require_once '../config.php'; require_once '../auth_guard.php'; guard('admin');
$active_page='audit_logs';

$filter_action = $_GET['action_type']??'';
$filter_table  = $_GET['table']??'';
$search        = trim($_GET['search']??'');
$page = max(1,(int)($_GET['page']??1)); $per_page=20; $offset=($page-1)*$per_page;

$where=['1=1']; $params=[];
if ($filter_action) { $where[]='al.action=?'; $params[]=$filter_action; }
if ($filter_table)  { $where[]='al.table_name=?'; $params[]=$filter_table; }
if ($search) {
    $where[]="(a.first_name LIKE ? OR a.last_name LIKE ? OR u.email LIKE ? OR al.ip_address LIKE ? OR al.new_value LIKE ?)";
    array_push($params,"%$search%","%$search%","%$search%","%$search%","%$search%");
}
$where_sql=implode(' AND ',$where);

$total=$pdo->prepare("SELECT COUNT(*) FROM audit_logs al LEFT JOIN users u ON u.id=al.user_id LEFT JOIN alumni a ON a.id=u.alumni_id WHERE $where_sql");
$total->execute($params); $total_count=$total->fetchColumn(); $total_pages=ceil($total_count/$per_page);

$logs=$pdo->prepare("
    SELECT al.*, COALESCE(NULLIF(TRIM(CONCAT(COALESCE(a.first_name,''),' ',COALESCE(a.last_name,''))),''), u.email, 'System') AS done_by, u.email AS user_email, u.role AS user_role
    FROM audit_logs al LEFT JOIN users u ON u.id=al.user_id LEFT JOIN alumni a ON a.id=u.alumni_id
    WHERE $where_sql ORDER BY al.created_at DESC LIMIT $per_page OFFSET $offset
");
$logs->execute($params);
$log_list=$logs->fetchAll(PDO::FETCH_ASSOC);
$action_types=['INSERT','UPDATE','DELETE','LOGIN','LOGIN_FAILED','LOGIN_LOCKED','LOGIN_DENIED','LOGOUT','PASSWORD_CHANGE','IMPORT','CANCEL','EMAIL'];
function audit_chip($a){ return match($a){'INSERT'=>'chip-green','UPDATE','CANCEL'=>'chip-blue','DELETE','LOGIN_FAILED','LOGIN_LOCKED','LOGIN_DENIED'=>'chip-red',default=>'chip-gray'}; }
function audit_fields($json){
    if(!$json) return '';
    $d=json_decode($json,true); if(!is_array($d)) return '';
    $o='';
    foreach($d as $k=>$v){ $o.='<div style="font-size:11px;"><span style="color:var(--text-light);">'.htmlspecialchars((string)$k).':</span> <code>'.htmlspecialchars(is_scalar($v)||$v===null?(string)$v:json_encode($v,JSON_UNESCAPED_UNICODE)).'</code></div>'; }
    return $o;
}
$tables=$pdo->query("SELECT DISTINCT table_name FROM audit_logs ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
?>
<?php
$page_title = "Audit Logs";
$user_role = 'Admin';
require 'includes/header.php';
?>
<style>
    .audit-changes-column,
    .audit-changes-cell { min-width: 260px; }
    .audit-changes-cell {
        white-space: normal;
        word-break: break-word;
        overflow-wrap: anywhere;
    }
    .audit-changes-cell code {
        display: inline-block;
        max-width: 100%;
        white-space: normal;
        word-break: break-word;
        overflow-wrap: anywhere;
    }
</style>
<div class="content">
        <div class="card">
            <div class="filter-bar">
                <form method="GET" style="display:contents;">
                    <div class="search-wrap"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg><input class="search-input" type="text" name="search" placeholder="Search name, email, IP or details..." value="<?= htmlspecialchars($search) ?>"></div>
                    <select class="select-field" name="action_type" style="width:auto;min-width:120px;"><option value="">All Actions</option><?php foreach($action_types as $at): ?><option value="<?= $at ?>" <?= $filter_action===$at?'selected':'' ?>><?= $at ?></option><?php endforeach; ?></select>
                    <select class="select-field" name="table" style="width:auto;min-width:130px;"><option value="">All Tables</option><?php foreach($tables as $t): ?><option value="<?= $t ?>" <?= $filter_table===$t?'selected':'' ?>><?= $t ?></option><?php endforeach; ?></select>
                    <button type="submit" class="btn-primary btn-sm">Filter</button>
                    <?php if ($search||$filter_action||$filter_table): ?><a href="audit_logs.php" class="btn-secondary btn-sm">Clear</a><?php endif; ?>
                </form>
            </div>
            <?php if (empty($log_list)): ?>
            <div class="empty-state"><svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg><p>Walang audit logs.</p></div>
            <?php else: ?>
            <div class="table-scroll">
            <table class="data-table">
                <thead><tr><th>Time</th><th>Action</th><th>Table</th><th>Record ID</th><th>Performed By</th><th>IP Address</th><th class="audit-changes-column">Changes</th></tr></thead>
                <tbody>
                    <?php foreach($log_list as $l): ?>
                    <tr>
                        <td style="font-size:12px;color:var(--text-light);white-space:nowrap;"><?= date('M j, Y',strtotime($l['created_at'])) ?><br><?= date('g:i A',strtotime($l['created_at'])) ?></td>
                        <td><span class="chip <?= audit_chip($l['action']) ?>"><?= htmlspecialchars($l['action']) ?></span></td>
                        <td><code><?= htmlspecialchars($l['table_name']) ?></code></td>
                        <td class="text-muted"><?= (int)$l['record_id'] > 0 ? '#'.(int)$l['record_id'] : '—' ?></td>
                        <td><div class="t-name"><?= htmlspecialchars($l['done_by']) ?></div><?php if(!$l['user_id'] && $l['action']==='LOGIN_FAILED'): ?><span style="font-size:10px;color:var(--text-light);">not signed in</span><?php endif; ?><?php if($l['user_role']): ?><span class="chip chip-gray" style="font-size:10px;"><?= ucfirst($l['user_role']) ?></span><?php endif; ?></td>
                        <td class="text-muted" style="font-size:12px;"><?= htmlspecialchars($l['ip_address']??'—') ?></td>
                        <td class="audit-changes-cell">
                            <?php $oldH=audit_fields($l['old_value']); $newH=audit_fields($l['new_value']); ?>
                            <?php if($oldH): ?><div style="font-size:10px;font-weight:700;color:#b91c1c;margin-top:2px;">BEFORE</div><?= $oldH ?><?php endif; ?>
                            <?php if($newH): ?><div style="font-size:10px;font-weight:700;color:#15803d;margin-top:2px;"><?= $oldH?'AFTER':'DETAILS' ?></div><?= $newH ?><?php endif; ?>
                            <?php if(!$oldH && !$newH): ?><span class="text-muted">—</span><?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php if ($total_pages>1): ?>
            <div class="pagination">
                <span class="page-info"><?= $total_count ?> logs · Page <?= $page ?> of <?= $total_pages ?></span>
                <?php if ($page>1): ?><a href="?page=<?= $page-1 ?>&action_type=<?= urlencode($filter_action) ?>&table=<?= urlencode($filter_table) ?>&search=<?= urlencode($search) ?>" class="page-btn">‹</a><?php endif; ?>
                <?php for($p=max(1,$page-2);$p<=min($total_pages,$page+2);$p++): ?><a href="?page=<?= $p ?>&action_type=<?= urlencode($filter_action) ?>&table=<?= urlencode($filter_table) ?>&search=<?= urlencode($search) ?>" class="page-btn <?= $p==$page?'active':'' ?>"><?= $p ?></a><?php endfor; ?>
                <?php if ($page<$total_pages): ?><a href="?page=<?= $page+1 ?>&action_type=<?= urlencode($filter_action) ?>&table=<?= urlencode($filter_table) ?>&search=<?= urlencode($search) ?>" class="page-btn">›</a><?php endif; ?>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
<?php
require 'includes/footer.php';
