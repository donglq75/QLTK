<?php
declare(strict_types=1);

/**
 * Shared responsive navigation for QLTK.
 * Menu visibility follows effective project roles; page-level authorization
 * must still be enforced by each endpoint.
 */
function qltk_nav_roles(PDO $db): array {
    $userId = (int)($_SESSION['uid'] ?? 0);
    $roles = [];
    if ($userId > 0) {
        $q = $db->prepare('SELECT role_key FROM project_user_roles WHERE user_id=? AND active=1');
        $q->execute([$userId]);
        $roles = array_values(array_unique(array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN))));
    }
    return [
        'admin' => (($_SESSION['role'] ?? '') === 'admin'),
        'specialist' => in_array('specialist', $roles, true),
        'project_lead' => in_array('project_lead', $roles, true),
        'director' => in_array('director', $roles, true),
    ];
}

function qltk_nav_items(array $roles, string $active): array {
    $items = [];
    $add = static function (string $key, string $label, string $url, string $group) use (&$items, $active): void {
        // One canonical entry per destination, regardless of how many roles a user holds.
        foreach ($items as $existing) if ($existing['key'] === $key) return;
        $items[] = ['key'=>$key,'label'=>$label,'url'=>$url,'group'=>$group,'active'=>$active===$key];
    };

    // A single overview entry prevents multi-role users from seeing role-specific
    // dashboard groups repeated in the drawer.
    $add('dashboard','Tổng quan công việc','dashboard.php','Tổng quan');

    if ($roles['admin'] || $roles['project_lead']) {
        $add('workspace','Project được giao','project_workspace.php','Dự án');
        $add('directory','Project Directory','project_directory.php','Dự án');
        $add('schedule','Tiến độ MPP','schedule.php','Dự án');
        $add('structure','Cấu trúc Project / WBS','project_structure.php','Dự án');
    } elseif ($roles['specialist'] || $roles['director']) {
        $add('schedule','Tiến độ MPP','schedule.php','Dự án');
    }
    $add('consultants','Hồ sơ TVTK dùng chung','consultant_catalog.php','Dự án');

    if ($roles['admin'] || $roles['specialist']) {
        $add('upload','Tiếp nhận & quản lý hồ sơ','upload_compose.php','Hồ sơ thiết kế');
        $add('resubmit','Hồ sơ bị trả lại · nộp lại','resubmit_rejected.php','Hồ sơ thiết kế');
        $add('library','Lịch sử hồ sơ','document_library.php','Hồ sơ thiết kế');
    }
    if ($roles['admin'] || $roles['project_lead'] || $roles['director']) {
        $add('review','Hàng đợi duyệt hồ sơ','document_review.php','Hồ sơ thiết kế');
        $add('releases','Gói phát hành','release_packages.php','Hồ sơ thiết kế');
        $add('products','Sản phẩm phát hành','released_products.php','Hồ sơ thiết kế');
    }

    $add('notifications','Thông báo','notification_center.php','Cá nhân');
    $add('profile','Tài khoản của tôi','profile.php','Cá nhân');

    if ($roles['admin']) {
        $add('users','Tài khoản & phân quyền','user_management.php','Quản trị');
        $add('disciplines','Danh mục bộ môn','index.php?page=disciplines','Quản trị');
        $add('onedrive','Kết nối OneDrive','index.php?page=onedrive','Quản trị');
    } elseif ($roles['director']) {
        $add('users','Tài khoản & phân vai','user_management.php','Quản trị');
    }

    if (!$roles['admin'] && !$roles['specialist'] && !$roles['project_lead'] && !$roles['director']) {
        $items = [];
        $add('home','Tổng quan','index.php?page=home','Tổng quan');
    }
    return $items;
}


function qltk_render_document_tabs(string $active): void {
    $tabs = [
        ['upload','Nộp hồ sơ','upload_compose.php'],
        ['resubmit','Bị trả lại · nộp lại','resubmit_rejected.php'],
        ['library','Lịch sử','document_library.php'],
    ];
    echo '<style>.qltk-doc-tabs{display:flex;gap:7px;overflow-x:auto;margin:14px auto 18px;padding:4px 0;border-bottom:1px solid #dce4ee}.qltk-doc-tab{white-space:nowrap;padding:10px 14px;border-radius:9px 9px 0 0;text-decoration:none;color:#52657c;font-size:13px;font-weight:700;border:1px solid transparent}.qltk-doc-tab:hover{background:#f1f5fa}.qltk-doc-tab.active{color:#1556a2;background:#eaf2fc;border-color:#d7e5f7;border-bottom-color:#eaf2fc}</style>';
    echo '<nav class="qltk-doc-tabs" aria-label="Quản lý hồ sơ">';
    foreach ($tabs as $tab) {
        $class = $tab[0] === $active ? 'qltk-doc-tab active' : 'qltk-doc-tab';
        echo '<a class="'.$class.'" href="'.$tab[2].'"'.($tab[0] === $active ? ' aria-current="page"' : '').'>'.htmlspecialchars($tab[1],ENT_QUOTES,'UTF-8').'</a>';
    }
    echo '</nav>';
}

function qltk_render_app_nav(PDO $db, string $active = '', string $appName = 'QLTK'): void {
    $roles = qltk_nav_roles($db);
    $items = qltk_nav_items($roles, $active);
    $roleLabels = [];
    if ($roles['admin']) $roleLabels[] = 'System Admin';
    if ($roles['specialist']) $roleLabels[] = 'Chuyên viên';
    if ($roles['project_lead']) $roleLabels[] = 'Chủ nhiệm';
    if ($roles['director']) $roleLabels[] = 'GĐB';
    $roleText = $roleLabels ? implode(' · ', $roleLabels) : 'Thành viên';
    $userId = (int)($_SESSION['uid'] ?? 0);
    $unreadNotifications = 0;
    try { $nq=$db->prepare('SELECT COUNT(*) FROM project_notifications WHERE user_id=? AND read_at IS NULL'); $nq->execute([$userId]); $unreadNotifications=(int)$nq->fetchColumn(); } catch (Throwable $ignored) {}
    foreach ($items as &$navItem) { if ($navItem['key']==='notifications' && $unreadNotifications>0) $navItem['label']='Thông báo · '.$unreadNotifications.' chưa đọc'; } unset($navItem);
    $userName = htmlspecialchars((string)($_SESSION['name'] ?? 'Người dùng'), ENT_QUOTES, 'UTF-8');
    $avatarPath = '';
    if ($userId > 0) { $avatarQ=$db->prepare('SELECT avatar_path FROM users WHERE id=? LIMIT 1'); $avatarQ->execute([$userId]); $avatarPath=(string)($avatarQ->fetchColumn() ?: ''); }
    $avatarHtml = (strpos($avatarPath, 'uploads/avatars/') === 0) ? '<img class="qltk-avatar" src="' . htmlspecialchars($avatarPath, ENT_QUOTES, 'UTF-8') . '" alt="Ảnh đại diện">' : '';
    $safeApp = htmlspecialchars($appName, ENT_QUOTES, 'UTF-8');
    echo '<style>
    .qltk-topbar{position:sticky;top:0;z-index:50;height:64px;background:#fff;border-bottom:1px solid #dce4ee;display:flex;align-items:center;gap:14px;padding:0 18px;color:#18304e}
    .qltk-menu-button{width:42px;height:42px;border:1px solid #dce4ee;border-radius:10px;background:#fff;color:#18304e;font-size:23px;line-height:1;cursor:pointer}
    .qltk-brand{font-size:18px;font-weight:750;color:#1556a2;text-decoration:none}
    .qltk-user{margin-left:auto;text-align:right;font-size:13px;display:flex;align-items:center;gap:9px}.qltk-user small{display:block;color:#64758b;margin-top:3px}.qltk-avatar{width:36px;height:36px;border-radius:50%;object-fit:cover;border:1px solid #dce4ee;background:#eef3f8}
    .qltk-drawer-backdrop{display:none;position:fixed;inset:64px 0 0;background:rgba(15,31,52,.32);z-index:48}
    .qltk-drawer{position:fixed;z-index:49;top:64px;bottom:0;left:0;width:min(310px,86vw);background:#fff;border-right:1px solid #dce4ee;box-shadow:12px 0 30px rgba(18,42,70,.12);padding:18px 14px;transform:translateX(-105%);transition:transform .2s ease;overflow:auto}
    .qltk-drawer.open{transform:translateX(0)}.qltk-drawer-backdrop.open{display:block}
    .qltk-nav-group{margin:10px 8px 6px;color:#8190a3;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.07em}
    .qltk-nav-link{display:block;padding:12px 13px;margin:3px 0;border-radius:9px;text-decoration:none;color:#263d59;font-size:14px}
    .qltk-nav-link:hover{background:#f1f5fa}.qltk-nav-link.active{background:#eaf2fc;color:#1556a2;font-weight:700}
    .qltk-drawer-foot{border-top:1px solid #e7edf4;margin-top:18px;padding:14px 9px;color:#64758b;font-size:12px}
    @media(max-width:520px){.qltk-topbar{padding:0 12px}.qltk-user{font-size:12px}.qltk-brand{font-size:17px}}
    </style>';
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    $logoutToken = htmlspecialchars((string)$_SESSION['csrf'], ENT_QUOTES, 'UTF-8');
    echo '<header class="qltk-topbar"><button class="qltk-menu-button" type="button" aria-label="Mở menu" aria-expanded="false" onclick="qltkToggleMenu()">☰</button>';
    echo '<a class="qltk-brand" href="' . ($roles['admin'] ? 'index.php' : 'dashboard.php') . '">' . $safeApp . '</a>';
    echo '<div class="qltk-user">' . $avatarHtml . '<span>' . $userName . '<small>' . htmlspecialchars($roleText, ENT_QUOTES, 'UTF-8') . '</small></span></div>';
    echo '<form method="post" action="index.php" style="margin:0"><input type="hidden" name="csrf" value="' . $logoutToken . '"><button type="submit" name="logout" value="1" style="border:1px solid #dce4ee;background:#fff;color:#18304e;border-radius:8px;padding:9px 11px;cursor:pointer">Thoát</button></form></header>';
    echo '<div class="qltk-drawer-backdrop" id="qltkBackdrop" onclick="qltkToggleMenu(false)"></div>';
    echo '<aside class="qltk-drawer" id="qltkDrawer" aria-label="Điều hướng QLTK">';
    $lastGroup = null;
    foreach ($items as $item) {
        if ($lastGroup !== $item['group']) {
            echo '<div class="qltk-nav-group">' . htmlspecialchars($item['group'], ENT_QUOTES, 'UTF-8') . '</div>';
            $lastGroup = $item['group'];
        }
        echo '<a class="qltk-nav-link' . ($item['active'] ? ' active' : '') . '" href="' . htmlspecialchars($item['url'], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') . '</a>';
    }
    echo '<div class="qltk-drawer-foot">QLTK · Quản lý hồ sơ thiết kế theo Project</div></aside>';
    echo '<script>
    function qltkToggleMenu(force){var d=document.getElementById("qltkDrawer"),b=document.getElementById("qltkBackdrop"),open=typeof force==="boolean"?force:!d.classList.contains("open");d.classList.toggle("open",open);b.classList.toggle("open",open);var btn=document.querySelector(".qltk-menu-button");if(btn)btn.setAttribute("aria-expanded",open?"true":"false");}
    document.addEventListener("keydown",function(e){if(e.key==="Escape")qltkToggleMenu(false);});
    </script>';
}
