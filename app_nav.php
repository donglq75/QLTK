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
        foreach ($items as $existing) if ($existing['key'] === $key) return;
        $isActive = $active === $key || ($key === 'release_hub' && in_array($active, ['releases','products'], true));
        $items[] = ['key'=>$key,'label'=>$label,'url'=>$url,'group'=>$group,'active'=>$isActive];
    };
    $add('dashboard','Tổng quan công việc','dashboard.php','Tổng quan');
    if ($roles['admin']) {
        $add('projects','Tạo & quản lý dự án','index.php?page=projects','Dự án');
    }
    if ($roles['admin'] || $roles['project_lead']) {
        $add('workspace','Project được giao','project_workspace.php','Dự án');
        $add('schedule','Tiến độ & WBS','schedule.php','Dự án');
    } elseif ($roles['specialist'] || $roles['director']) {
        $add('schedule','Tiến độ & WBS','schedule.php','Dự án');
    }
    if ($roles['admin'] || $roles['specialist'] || $roles['project_lead'] || $roles['director']) {
        $add('directory','Project Directory','project_directory.php','Dự án');
    }
    if ($roles['admin'] || $roles['specialist']) {
        $add('upload','Tiếp nhận & quản lý hồ sơ','upload_compose.php','Hồ sơ thiết kế');
        $add('resubmit','Hồ sơ bị trả lại · nộp lại','resubmit_rejected.php','Hồ sơ thiết kế');
        $add('library','Lịch sử hồ sơ','document_library.php','Hồ sơ thiết kế');
    }
    if ($roles['admin'] || $roles['specialist'] || $roles['project_lead'] || $roles['director']) {
        $add('current_drawings','Bản vẽ CURRENT toàn dự án','specialist_current_drawings.php','Hồ sơ thiết kế');
    }
    if ($roles['admin'] || $roles['specialist'] || $roles['project_lead'] || $roles['director']) {
        if ($roles['admin'] || $roles['project_lead'] || $roles['director']) {
            $add('review','Hàng đợi duyệt hồ sơ','document_review.php','Hồ sơ thiết kế');
        }
        $add('release_hub','Gói & sản phẩm phát hành','release_packages.php','Phát hành');
    }
    if ($roles['admin'] || $roles['project_lead'] || $roles['director']) {
        $add('onedrive_requests','Đề xuất cấu trúc OneDrive','onedrive_structure_requests.php','Quản trị');
    }
    if ($roles['admin']) {
        $add('users','Tài khoản & phân quyền','user_management.php','Quản trị');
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
    require_once __DIR__.'/qltk_i18n.php';
    $tabs = [
        ['upload','Nộp hồ sơ','upload_compose.php'],
        ['current_drawings','Bản vẽ CURRENT','specialist_current_drawings.php'],
        ['resubmit','Bị trả lại · nộp lại','resubmit_rejected.php'],
        ['library','Lịch sử','document_library.php'],
    ];
    echo '<style>.qltk-doc-tabs{display:flex;gap:7px;overflow-x:auto;margin:14px auto 18px;padding:4px 0;border-bottom:1px solid #dce4ee}.qltk-doc-tab{white-space:nowrap;padding:10px 14px;border-radius:9px 9px 0 0;text-decoration:none;color:#52657c;font-size:13px;font-weight:700;border:1px solid transparent}.qltk-doc-tab:hover{background:#f1f5fa}.qltk-doc-tab.active{color:#1556a2;background:#eaf2fc;border-color:#d7e5f7;border-bottom-color:#eaf2fc}</style>';
    echo '<nav class="qltk-doc-tabs" aria-label="Quản lý hồ sơ">';
    foreach ($tabs as $tab) {
        $class = $tab[0] === $active ? 'qltk-doc-tab active' : 'qltk-doc-tab';
        echo '<a class="'.$class.'" href="'.$tab[2].'"'.($tab[0] === $active ? ' aria-current="page"' : '').'>'.htmlspecialchars(qltk_t($tab[1]),ENT_QUOTES,'UTF-8').'</a>';
    }
    echo '</nav>';
}

function qltk_render_release_tabs(string $active): void {
    require_once __DIR__.'/qltk_i18n.php';
    $tabs = [
        ['releases','Quản lý gói & link','release_packages.php'],
        ['products','Sản phẩm đã phát hành','released_products.php'],
    ];
    echo '<style>.qltk-release-tabs{display:flex;gap:7px;overflow-x:auto;margin:14px auto 18px;padding:4px 0;border-bottom:1px solid #dce4ee}.qltk-release-tab{white-space:nowrap;padding:10px 14px;border-radius:9px 9px 0 0;text-decoration:none;color:#52657c;font-size:13px;font-weight:700;border:1px solid transparent}.qltk-release-tab:hover{background:#f1f5fa}.qltk-release-tab.active{color:#1556a2;background:#eaf2fc;border-color:#d7e5f7;border-bottom-color:#eaf2fc}</style>';
    echo '<nav class="qltk-release-tabs" aria-label="Phát hành">';
    foreach ($tabs as $tab) {
        $class = $tab[0] === $active ? 'qltk-release-tab active' : 'qltk-release-tab';
        echo '<a class="'.$class.'" href="'.$tab[2].'"'.($tab[0] === $active ? ' aria-current="page"' : '').'>'.htmlspecialchars(qltk_t($tab[1]),ENT_QUOTES,'UTF-8').'</a>';
    }
    echo '</nav>';
}

function qltk_render_app_nav(PDO $db, string $active = '', string $appName = 'QLTK'): void {
    require_once __DIR__.'/project_notifications_lib.php';
    require_once __DIR__.'/qltk_i18n.php';
    $roles = qltk_nav_roles($db);
    $items = qltk_nav_items($roles, $active);
    $roleLabels = [];
    if ($roles['admin']) $roleLabels[] = 'System Admin';
    if ($roles['specialist']) $roleLabels[] = 'Chuyên viên';
    if ($roles['project_lead']) $roleLabels[] = 'Chủ nhiệm';
    if ($roles['director']) $roleLabels[] = 'GĐB';

    $userId = (int)($_SESSION['uid'] ?? 0);
    qltk_sync_pending_review_notifications($db, $userId);
    qltk_sync_pending_release_package_notifications($db, $userId);
    qltk_sync_package_update_assessment_notifications($db, $userId);
    $unreadNotifications = qltk_unread_notification_count($db, $userId);
    $userNameRaw = (string)($_SESSION['name'] ?? 'Người dùng');
    $userName = htmlspecialchars($userNameRaw, ENT_QUOTES, 'UTF-8');
    $initial = htmlspecialchars(mb_substr(trim($userNameRaw) !== '' ? trim($userNameRaw) : 'U', 0, 1, 'UTF-8'), ENT_QUOTES, 'UTF-8');
    $avatarPath = '';
    if ($userId > 0) {
        $avatarQ=$db->prepare('SELECT avatar_path,ui_language FROM users WHERE id=? LIMIT 1');
        $avatarQ->execute([$userId]);
        $avatarRow=$avatarQ->fetch(PDO::FETCH_ASSOC) ?: [];
        $avatarPath=(string)($avatarRow['avatar_path'] ?? '');
        $savedLanguage=(string)($avatarRow['ui_language'] ?? 'vi');
        $_SESSION['ui_language']=in_array($savedLanguage,['vi','en','zh'],true)?$savedLanguage:'vi';
    }
    foreach ($items as &$navItem) { $navItem['label']=qltk_t($navItem['label']); $navItem['group']=qltk_t($navItem['group']); }
    unset($navItem);
    $roleLabels = array_map('qltk_t', $roleLabels);
    $roleText = $roleLabels ? implode(' · ', $roleLabels) : qltk_t('Thành viên');
    $avatarHtml = (strpos($avatarPath, 'uploads/avatars/') === 0)
        ? '<img class="qltk-avatar" src="' . htmlspecialchars($avatarPath, ENT_QUOTES, 'UTF-8') . '" alt="'.htmlspecialchars(qltk_t('Ảnh đại diện'),ENT_QUOTES,'UTF-8').'">'
        : '<span class="qltk-avatar qltk-avatar-fallback">'.$initial.'</span>';
    $safeApp = htmlspecialchars($appName, ENT_QUOTES, 'UTF-8');
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    $logoutToken = htmlspecialchars((string)$_SESSION['csrf'], ENT_QUOTES, 'UTF-8');
    echo '<style>
    .qltk-topbar{position:sticky;top:0;z-index:60;height:64px;background:#fff;border-bottom:1px solid #dce4ee;display:flex;align-items:center;gap:14px;padding:0 18px;color:#18304e}
    .qltk-menu-button{width:42px;height:42px;border:1px solid #dce4ee;border-radius:10px;background:#fff;color:#18304e;font-size:23px;line-height:1;cursor:pointer}
    .qltk-brand{font-size:18px;font-weight:750;color:#1556a2;text-decoration:none}
    .qltk-top-actions{margin-left:auto;display:flex;align-items:center;gap:12px}
    .qltk-bell{width:40px;height:40px;border:1px solid #dce4ee;border-radius:50%;display:flex;align-items:center;justify-content:center;color:#29445f;text-decoration:none;position:relative;background:#fff}
    .qltk-bell:hover,.qltk-account>summary:hover{background:#f3f7fc}
    .qltk-bell svg{width:20px;height:20px;display:block}
    .qltk-bell-count{position:absolute;top:-5px;right:-5px;min-width:18px;height:18px;padding:0 4px;border-radius:10px;background:#d83b42;color:#fff;font-size:10px;font-weight:700;line-height:18px;text-align:center;border:2px solid #fff}
    .qltk-language{display:flex;align-items:center}.qltk-language select{height:36px;max-width:112px;border:1px solid #dce4ee;border-radius:9px;background:#fff;color:#29445f;padding:0 7px;font-size:12px;font-weight:700;cursor:pointer}
    .qltk-account{position:relative}
    .qltk-account>summary{list-style:none;cursor:pointer;display:flex;align-items:center;gap:6px;padding:3px 7px 3px 3px;border:1px solid transparent;border-radius:24px}
    .qltk-account>summary::-webkit-details-marker{display:none}
    .qltk-avatar{width:36px;height:36px;border-radius:50%;object-fit:cover;border:1px solid #dce4ee;background:#eef3f8;display:inline-flex;align-items:center;justify-content:center}
    .qltk-avatar-fallback{font-weight:700;color:#1556a2}
    .qltk-account-chevron{font-size:12px;color:#64758b;padding-right:2px}
    .qltk-account-menu{position:absolute;right:0;top:48px;width:250px;background:#fff;border:1px solid #dce4ee;border-radius:12px;box-shadow:0 12px 32px rgba(18,42,70,.16);padding:8px;z-index:80}
    .qltk-account-head{padding:10px 10px 12px;border-bottom:1px solid #e8edf3;margin-bottom:6px}
    .qltk-account-name{font-size:14px;font-weight:700;color:#18304e;overflow-wrap:anywhere}
    .qltk-account-role{font-size:12px;color:#64758b;margin-top:4px}
    .qltk-account-link{display:block;padding:10px;border-radius:8px;text-decoration:none;color:#263d59;font-size:13px}
    .qltk-account-link:hover{background:#f1f5fa}
    .qltk-account-logout{width:100%;text-align:left;padding:10px;border:0;border-radius:8px;background:#fff;color:#963b3b;font-size:13px;cursor:pointer}
    .qltk-account-logout:hover{background:#fff2f2}
    .qltk-drawer-backdrop{display:none;position:fixed;inset:64px 0 0;background:rgba(15,31,52,.32);z-index:48}
    .qltk-drawer{position:fixed;z-index:49;top:64px;bottom:0;left:0;width:min(310px,86vw);background:#fff;border-right:1px solid #dce4ee;box-shadow:12px 0 30px rgba(18,42,70,.12);padding:18px 14px;transform:translateX(-105%);transition:transform .2s ease;overflow:auto}
    .qltk-drawer.open{transform:translateX(0)}.qltk-drawer-backdrop.open{display:block}
    .qltk-nav-group{margin:10px 8px 6px;color:#8190a3;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.07em}
    .qltk-nav-link{display:block;padding:12px 13px;margin:3px 0;border-radius:9px;text-decoration:none;color:#263d59;font-size:14px}
    .qltk-nav-link:hover{background:#f1f5fa}.qltk-nav-link.active{background:#eaf2fc;color:#1556a2;font-weight:700}
    .qltk-drawer-foot{border-top:1px solid #e7edf4;margin-top:18px;padding:14px 9px;color:#64758b;font-size:12px}
    @media(max-width:520px){.qltk-topbar{padding:0 10px;gap:9px}.qltk-brand{font-size:17px}.qltk-top-actions{gap:7px}.qltk-bell{width:38px;height:38px}.qltk-language select{max-width:94px;padding:0 4px}.qltk-account-menu{right:-2px}}
    </style>';
    echo '<header class="qltk-topbar"><button class="qltk-menu-button" type="button" aria-label="'.htmlspecialchars(qltk_t('Mở menu'),ENT_QUOTES,'UTF-8').'" aria-expanded="false" onclick="qltkToggleMenu()">☰</button>';
    echo '<a class="qltk-brand" href="' . ($roles['admin'] ? 'index.php' : 'dashboard.php') . '">' . $safeApp . '</a>';
    echo '<div class="qltk-top-actions">';
    echo '<a class="qltk-bell" href="notification_center.php" aria-label="'.htmlspecialchars(qltk_t('Thông báo').($unreadNotifications>0?', '.$unreadNotifications.' '.qltk_t('thông báo chưa đọc'):''),ENT_QUOTES,'UTF-8').'" title="'.htmlspecialchars(qltk_t('Thông báo'),ENT_QUOTES,'UTF-8').'">';
    echo '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/><path d="M10 21h4"/></svg>';
    if($unreadNotifications>0)echo '<span class="qltk-bell-count">'.($unreadNotifications>99?'99+':$unreadNotifications).'</span>';
    echo '</a>';
    $currentLanguage=qltk_language();
    $returnTo=(string)($_SERVER['REQUEST_URI']??'dashboard.php');
    if($returnTo===''||preg_match('~^(?:https?:)?//|^[a-z][a-z0-9+.-]*:|[\\r\\n]~i',$returnTo)||strpos($returnTo,'\\\\')!==false)$returnTo='dashboard.php';
    echo '<form class="qltk-language" method="post" action="set_language.php" title="'.htmlspecialchars(qltk_t('Chọn ngôn ngữ'),ENT_QUOTES,'UTF-8').'"><input type="hidden" name="csrf" value="'.$logoutToken.'"><input type="hidden" name="return_to" value="'.htmlspecialchars($returnTo,ENT_QUOTES,'UTF-8').'"><select name="ui_language" aria-label="'.htmlspecialchars(qltk_t('Chọn ngôn ngữ'),ENT_QUOTES,'UTF-8').'" onchange="this.form.submit()"><option value="vi"'.($currentLanguage==='vi'?' selected':'').'>🇻🇳 VI</option><option value="en"'.($currentLanguage==='en'?' selected':'').'>🇬🇧 EN</option><option value="zh"'.($currentLanguage==='zh'?' selected':'').'>🇨🇳 中文</option></select></form>';
    echo '<details class="qltk-account"><summary aria-label="'.htmlspecialchars(qltk_t('Tài khoản'),ENT_QUOTES,'UTF-8').'">'.$avatarHtml.'<span class="qltk-account-chevron">⌄</span></summary><div class="qltk-account-menu"><div class="qltk-account-head"><div class="qltk-account-name">'.$userName.'</div><div class="qltk-account-role">'.htmlspecialchars($roleText,ENT_QUOTES,'UTF-8').'</div></div>';
    echo '<a class="qltk-account-link" href="profile.php">'.htmlspecialchars(qltk_t('Tài khoản của tôi'),ENT_QUOTES,'UTF-8').'</a>';
    echo '<form method="post" action="index.php" style="margin:0"><input type="hidden" name="csrf" value="'.$logoutToken.'"><button class="qltk-account-logout" type="submit" name="logout" value="1">'.htmlspecialchars(qltk_t('Đăng xuất'),ENT_QUOTES,'UTF-8').'</button></form></div></details>';
    echo '</div></header>';
    echo '<div class="qltk-drawer-backdrop" id="qltkBackdrop" onclick="qltkToggleMenu(false)"></div>';
    echo '<aside class="qltk-drawer" id="qltkDrawer" aria-label="'.htmlspecialchars(qltk_t('Điều hướng QLTK'),ENT_QUOTES,'UTF-8').'">';
    $lastGroup = null;
    foreach ($items as $item) {
        if ($lastGroup !== $item['group']) {
            echo '<div class="qltk-nav-group">' . htmlspecialchars($item['group'], ENT_QUOTES, 'UTF-8') . '</div>';
            $lastGroup = $item['group'];
        }
        echo '<a class="qltk-nav-link' . ($item['active'] ? ' active' : '') . '" href="' . htmlspecialchars($item['url'], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') . '</a>';
    }
    echo '<div class="qltk-drawer-foot">'.htmlspecialchars(qltk_t('QLTK · Quản lý hồ sơ thiết kế theo Project'),ENT_QUOTES,'UTF-8').'</div></aside>';
    echo '<script>\n    var qltkSortLabel=' . json_encode(qltk_t('bấm để sắp xếp'),JSON_UNESCAPED_UNICODE) . ';\n    function qltkToggleMenu(force){var d=document.getElementById("qltkDrawer"),b=document.getElementById("qltkBackdrop"),open=typeof force==="boolean"?force:!d.classList.contains("open");d.classList.toggle("open",open);b.classList.toggle("open",open);var btn=document.querySelector(".qltk-menu-button");if(btn)btn.setAttribute("aria-expanded",open?"true":"false");}
    document.addEventListener("keydown",function(e){if(e.key==="Escape"){qltkToggleMenu(false);var a=document.querySelector(".qltk-account");if(a)a.removeAttribute("open");}});
    document.addEventListener("click",function(e){var a=document.querySelector(".qltk-account");if(a&&a.open&&!a.contains(e.target))a.removeAttribute("open");});

    // Shared Windows-Explorer-style sorting for data tables across QLTK.
    (function(){
      function textOf(el){return (el&&el.getAttribute("data-sort-value")!==null?el.getAttribute("data-sort-value"):(el?el.textContent:"")).replace(/\\s+/g," ").trim();}
      function stageRank(v){var s=String(v||"").toUpperCase();var m=s.match(/\\b(BVTC|TKKT|TKCS|CONCEPT)\\b/);if(!m)return 99;return {"CONCEPT":1,"TKCS":2,"TKKT":3,"BVTC":4}[m[1]]||99;}
      function parseDate(v){
        var s=String(v||"").trim(),m=s.match(/^(\\d{1,2})[\\/-](\\d{1,2})[\\/-](\\d{2,4})/);
        if(m){var y=Number(m[3]);if(y<100)y+=2000;return new Date(y,Number(m[2])-1,Number(m[1])).getTime();}
        var t=Date.parse(s);return isNaN(t)?null:t;
      }
      function parseNumber(v){
        var s=String(v||"").replace(/[^0-9,.-]/g,"");
        if(s.indexOf(",")>=0&&s.indexOf(".")>=0)s=s.replace(/\\./g,"").replace(",",".");
        else if((s.match(/\\./g)||[]).length>1)s=s.replace(/\\./g,"");
        else s=s.replace(",",".");
        var n=Number(s);return isNaN(n)?null:n;
      }
      function compare(a,b,kind,dir){
        if(a===""&&b!=="")return 1;if(b===""&&a!=="")return -1;
        var c=0;
        if(kind==="stage"){var ar=stageRank(a),br=stageRank(b);c=ar-br;if(c===0)c=a.localeCompare(b,"vi",{numeric:true,sensitivity:"base"});}
        else if(kind==="number"){var an=parseNumber(a),bn=parseNumber(b);if(an!==null&&bn!==null)c=an-bn;else c=a.localeCompare(b,"vi",{numeric:true,sensitivity:"base"});}
        else if(kind==="date"){var ad=parseDate(a),bd=parseDate(b);if(ad!==null&&bd!==null)c=ad-bd;else c=a.localeCompare(b,"vi",{numeric:true,sensitivity:"base"});}
        else c=a.localeCompare(b,"vi",{numeric:true,sensitivity:"base"});
        return c*dir;
      }
      function sortKind(label){
        var h=String(label||"").toLowerCase();
        if(/giai đoạn|giai doan/.test(h))return "stage";
        if(/ngày|thời điểm|thoi diem|thời gian|created|updated/.test(h))return "date";
        if(/dung lượng|kích thước|phan tram|\%|khối lượng|so luong|số lượng|stt/.test(h))return "number";
        return "text";
      }
      function init(){
        var tables=document.querySelectorAll("table");
        for(var ti=0;ti<tables.length;ti++){
          var table=tables[ti];if(table.hasAttribute("data-no-sort")||table.getAttribute("data-sort-ready")==="1")continue;
          var head=table.tHead;
          // Support legacy tables whose first row of <th> cells is placed directly in <tbody>.
          if(!head||!head.rows.length){
            var firstBody=table.tBodies&&table.tBodies.length?table.tBodies[0]:null;
            var firstRow=firstBody&&firstBody.rows.length?firstBody.rows[0]:null;
            if(firstRow&&firstRow.cells.length&&Array.prototype.every.call(firstRow.cells,function(cell){return cell.tagName==="TH";})){
              head=table.createTHead();
              head.appendChild(firstRow);
            }
          }
          if(!head||!head.rows.length)continue;
          var headers=head.rows[head.rows.length-1].cells;if(!headers||!headers.length)continue;
          var bodies=table.tBodies;if(!bodies.length)continue;
          table.setAttribute("data-sort-ready","1");
          var activeHeader=null,activeDirection=0;
          for(let ci=0;ci<headers.length;ci++){
            (function(th,index){
              var label=textOf(th);
              if(!label||/^(thao tác|thao tac|hành động|hanh dong|tác vụ|tac vu|chọn|chon)$/i.test(label)||th.querySelector("a,button,input,select"))return;
              th.classList.add("qltk-sortable-th");th.setAttribute("role","button");th.setAttribute("tabindex","0");th.setAttribute("aria-label",label+"; "+qltkSortLabel);
              var arrow=document.createElement("span");arrow.className="qltk-sort-arrow";arrow.setAttribute("aria-hidden","true");th.appendChild(arrow);
              function run(){
                if(activeHeader===th)activeDirection=activeDirection===1?-1:1;else{activeHeader=th;activeDirection=1;}
                var direction=activeDirection;
                for(var hi=0;hi<headers.length;hi++){headers[hi].removeAttribute("aria-sort");var old=headers[hi].querySelector(".qltk-sort-arrow");if(old)old.textContent="";}
                th.setAttribute("aria-sort",direction===1?"ascending":"descending");arrow.textContent=direction===1?"▲":"▼";
                var kind=sortKind(label);
                for(var bi=0;bi<bodies.length;bi++){
                  var body=bodies[bi],rows=Array.prototype.slice.call(body.rows);
                  if(rows.length<2||rows.some(function(row){return row.cells.length===1&&row.cells[0].colSpan>1;}))continue;
                  rows.sort(function(ra,rb){
                    var av=textOf(ra.cells[index]),bv=textOf(rb.cells[index]);
                    return compare(av,bv,kind,direction);
                  });
                  for(var ri=0;ri<rows.length;ri++)body.appendChild(rows[ri]);
                }
              }
              th.addEventListener("click",run);
              th.addEventListener("keydown",function(e){if(e.key==="Enter"||e.key===" "){e.preventDefault();run();}});
            })(headers[ci],ci);
          }
        }
      }
      var style=document.createElement("style");style.textContent=".qltk-sortable-th{cursor:pointer;user-select:none;white-space:normal}.qltk-sortable-th:hover{background:rgba(21,86,162,.07)}.qltk-sort-arrow{display:inline-block;margin-left:6px;font-size:10px;color:#1556a2;vertical-align:middle;min-width:10px}.qltk-sortable-th[aria-sort=ascending],.qltk-sortable-th[aria-sort=descending]{color:#1556a2}";document.head.appendChild(style);
      if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",init);else init();
    })();
    </script>';
}
