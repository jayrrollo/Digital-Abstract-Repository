<?php
// includes/services/activity_logs_service.php
// Shared service for Coordinator + Head Activity Logs
// - Research logs fetch (with optional dept filter + search + paging)
// - User activity logs fetch (scoped or global + search + paging)
// - Optional prune helper for coordinator personal logs
// - Shared render helpers (rows + prev/next pager)

if (!function_exists('al_h')) {
  function al_h($s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
  }
}

if (!function_exists('al_badge_for_action')) {
  function al_badge_for_action($act): string {
    $a = strtoupper(trim((string)$act));
    if (in_array($a, ['CREATE','UPLOAD'], true)) return 'success';
    if (in_array($a, ['EDIT','UPDATE','RENAME'], true)) return 'info';
    if (in_array($a, ['DELETE','REMOVE'], true)) return 'danger';
    if (in_array($a, ['ARCHIVE','RESTORE','PUBLISH','UNPUBLISH'], true)) return 'warning';
    return 'secondary';
  }
}

if (!function_exists('al_badge_for_type')) {
  function al_badge_for_type($t): string {
    $a = strtoupper(trim((string)$t));
    if ($a === 'LOGIN' || $a === 'LOGOUT') return 'primary';
    if (in_array($a, ['PROFILE_UPDATE','PASSWORD_CHANGE'], true)) return 'info';
    if (in_array($a, ['CREATE','UPDATE'], true)) return 'success';
    if ($a === 'DELETE') return 'danger';
    return 'secondary';
  }
}

/**
 * bind_param needs references; this helper keeps it safe.
 */
if (!function_exists('al_bind_dynamic')) {
  function al_bind_dynamic(mysqli_stmt $stmt, string $types, array $params): void {
    $refs = [];
    $refs[] = &$types;
    foreach ($params as $k => $v) {
      $refs[] = &$params[$k];
    }
    call_user_func_array([$stmt, 'bind_param'], $refs);
  }
}

if (!function_exists('al_fetch_departments')) {
  function al_fetch_departments(mysqli $conn): array {
    $out = [];
    if ($rs = $conn->query("SELECT departmentID AS id, departmentName AS name FROM tbl_departments ORDER BY departmentName ASC")) {
      while ($row = $rs->fetch_assoc()) $out[] = $row;
      $rs->close();
    }
    return $out;
  }
}

/**
 * Fetch research logs
 * Options:
 *  - deptId (int): department filter (optional unless forceDept=true)
 *  - forceDept (bool): if true and deptId=0 => return empty result
 *  - q (string): search text
 *  - page (int), perPage (int)
 *  - includeDeptName (bool): include departmentName in list rows (Head uses this)
 */
if (!function_exists('al_fetch_research_logs')) {
  function al_fetch_research_logs(mysqli $conn, array $opt): array {
    $deptId          = (int)($opt['deptId'] ?? 0);
    $forceDept       = !empty($opt['forceDept']);
    $q               = trim((string)($opt['q'] ?? ''));
    $page            = max(1, (int)($opt['page'] ?? 1));
    $perPage         = max(1, (int)($opt['perPage'] ?? 10));
    $includeDeptName = !empty($opt['includeDeptName']);
    $off             = ($page - 1) * $perPage;

    if ($forceDept && $deptId <= 0) {
      return [
        'total' => 0,
        'page' => $page,
        'perPage' => $perPage,
        'totalPages' => 1,
        'rows' => [],
      ];
    }

    $where  = " 1=1 ";
    $types  = '';
    $vals   = [];

    if ($deptId > 0) {
      $where .= " AND r.departmentID = ? ";
      $types .= 'i';
      $vals[] = $deptId;
    }

    if ($q !== '') {
      $needle = '%' . strtolower($q) . '%';
      $where .= " AND (
          LOWER(rl.action) LIKE ?
          OR LOWER(rl.details) LIKE ?
          OR LOWER(r.researchTitle) LIKE ?
          OR DATE_FORMAT(rl.loggedAt, '%Y-%m-%d %H:%i:%s') LIKE ?
          OR CAST(rl.researchID AS CHAR) LIKE ?
          OR CAST(r.researchYear AS CHAR) LIKE ?
      ) ";
      $types .= 'ssssss';
      array_push($vals, $needle, $needle, $needle, $needle, $needle, $needle);

      // Head can also search department name (only if we join it)
      if ($includeDeptName) {
        $where = str_replace(") ", " OR LOWER(d.departmentName) LIKE ? ) ", $where);
        $types .= 's';
        $vals[] = $needle;
      }
    }

    // Count
    $total = 0;
    $sqlCount = "
      SELECT COUNT(*) AS cnt
      FROM tbl_researchLogs rl
      LEFT JOIN tbl_research r ON r.researchID = rl.researchID
      " . ($includeDeptName ? "LEFT JOIN tbl_departments d ON d.departmentID = r.departmentID" : "") . "
      WHERE {$where}
    ";
    if ($st = $conn->prepare($sqlCount)) {
      if ($types !== '') al_bind_dynamic($st, $types, $vals);
      $st->execute();
      if ($res = $st->get_result()) $total = (int)($res->fetch_assoc()['cnt'] ?? 0);
      $st->close();
    }

    // List
    $rows = [];
    $sqlList = "
      SELECT
        rl.logID, rl.researchID, rl.userID, rl.action, rl.details, rl.loggedAt,
        COALESCE(r.researchTitle,'') AS researchTitle,
        r.researchYear
        " . ($includeDeptName ? ", r.departmentID, COALESCE(d.departmentName,'') AS departmentName" : "") . "
      FROM tbl_researchLogs rl
      LEFT JOIN tbl_research r ON r.researchID = rl.researchID
      " . ($includeDeptName ? "LEFT JOIN tbl_departments d ON d.departmentID = r.departmentID" : "") . "
      WHERE {$where}
      ORDER BY rl.loggedAt DESC, rl.logID DESC
      LIMIT ?, ?
    ";
    if ($st = $conn->prepare($sqlList)) {
      $typesL = $types . 'ii';
      $valsL  = array_merge($vals, [$off, $perPage]);
      al_bind_dynamic($st, $typesL, $valsL);
      $st->execute();
      if ($res = $st->get_result()) $rows = $res->fetch_all(MYSQLI_ASSOC);
      $st->close();
    }

    $totalPages = max(1, (int)ceil($total / $perPage));

    return [
      'total' => $total,
      'page' => $page,
      'perPage' => $perPage,
      'totalPages' => $totalPages,
      'rows' => $rows,
    ];
  }
}

/**
 * Prune scoped user activity logs to keep latest $maxKeep rows in (userID OR performedBy) scope.
 */
if (!function_exists('al_prune_user_activity_scope')) {
  function al_prune_user_activity_scope(mysqli $conn, int $userId, int $maxKeep): void {
    if ($userId <= 0 || $maxKeep <= 0) return;

    $sqlCount = "SELECT COUNT(*) AS cnt FROM tbl_userActivityLogs WHERE (userID=? OR performedBy=?)";
    $total = 0;

    if ($st = $conn->prepare($sqlCount)) {
      $st->bind_param('ii', $userId, $userId);
      $st->execute();
      if ($res = $st->get_result()) $total = (int)($res->fetch_assoc()['cnt'] ?? 0);
      $st->close();
    }

    if ($total <= $maxKeep) return;

    $sqlDel = "
      DELETE FROM tbl_userActivityLogs
      WHERE (userID=? OR performedBy=?)
        AND activityID NOT IN (
          SELECT activityID FROM (
            SELECT activityID
            FROM tbl_userActivityLogs
            WHERE (userID=? OR performedBy=?)
            ORDER BY activityAt DESC, activityID DESC
            LIMIT ?
          ) AS keep_ids
        )
    ";
    if ($st = $conn->prepare($sqlDel)) {
      $st->bind_param('iiiii', $userId, $userId, $userId, $userId, $maxKeep);
      $st->execute();
      $st->close();
    }
  }
}

/**
 * Fetch user activity logs
 * Options:
 *  - scopeUserId (int): if set => WHERE (userID=? OR performedBy=?)
 *  - q (string): optional search (works best when joinUsers=true)
 *  - page (int), perPage (int)
 *  - joinUsers (bool): join tbl_users to show targetUser/actorUser (Head uses this)
 */
if (!function_exists('al_fetch_user_activity_logs')) {
  function al_fetch_user_activity_logs(mysqli $conn, array $opt): array {
    $scopeUserId = (int)($opt['scopeUserId'] ?? 0);
    $q           = trim((string)($opt['q'] ?? ''));
    $page        = max(1, (int)($opt['page'] ?? 1));
    $perPage     = max(1, (int)($opt['perPage'] ?? 10));
    $joinUsers   = !empty($opt['joinUsers']);
    $off         = ($page - 1) * $perPage;

    $where = " 1=1 ";
    $types = '';
    $vals  = [];

    if ($scopeUserId > 0) {
      $where .= " AND (ual.userID=? OR ual.performedBy=?) ";
      $types .= 'ii';
      $vals[] = $scopeUserId;
      $vals[] = $scopeUserId;
    }

    if ($q !== '') {
      $needle = '%' . strtolower($q) . '%';
      $where .= " AND (
        LOWER(ual.activityType) LIKE ?
        OR LOWER(ual.activityDetails) LIKE ?
        OR DATE_FORMAT(ual.activityAt, '%Y-%m-%d %H:%i:%s') LIKE ?
      ) ";
      $types .= 'sss';
      array_push($vals, $needle, $needle, $needle);

      if ($joinUsers) {
        $where = str_replace(") ", " OR LOWER(u1.userName) LIKE ? OR LOWER(u2.userName) LIKE ? ) ", $where);
        $types .= 'ss';
        $vals[] = $needle;
        $vals[] = $needle;
      }
    }

    // Count
    $total = 0;
    $sqlCount = "
      SELECT COUNT(*) AS cnt
      FROM tbl_userActivityLogs ual
      " . ($joinUsers ? "
        LEFT JOIN tbl_users u1 ON u1.userID = ual.userID
        LEFT JOIN tbl_users u2 ON u2.userID = ual.performedBy
      " : "") . "
      WHERE {$where}
    ";
    if ($st = $conn->prepare($sqlCount)) {
      if ($types !== '') al_bind_dynamic($st, $types, $vals);
      $st->execute();
      if ($res = $st->get_result()) $total = (int)($res->fetch_assoc()['cnt'] ?? 0);
      $st->close();
    }

    // List
    $rows = [];
    $sqlList = "
      SELECT
        ual.activityID, ual.userID, ual.performedBy, ual.activityType, ual.activityDetails, ual.activityAt
        " . ($joinUsers ? ",
          COALESCE(u1.userName,'') AS targetUser,
          COALESCE(u2.userName,'') AS actorUser
        " : "") . "
      FROM tbl_userActivityLogs ual
      " . ($joinUsers ? "
        LEFT JOIN tbl_users u1 ON u1.userID = ual.userID
        LEFT JOIN tbl_users u2 ON u2.userID = ual.performedBy
      " : "") . "
      WHERE {$where}
      ORDER BY ual.activityAt DESC, ual.activityID DESC
      LIMIT ?, ?
    ";
    if ($st = $conn->prepare($sqlList)) {
      $typesL = $types . 'ii';
      $valsL  = array_merge($vals, [$off, $perPage]);
      al_bind_dynamic($st, $typesL, $valsL);
      $st->execute();
      if ($res = $st->get_result()) $rows = $res->fetch_all(MYSQLI_ASSOC);
      $st->close();
    }

    $totalPages = max(1, (int)ceil($total / $perPage));

    return [
      'total' => $total,
      'page' => $page,
      'perPage' => $perPage,
      'totalPages' => $totalPages,
      'rows' => $rows,
    ];
  }
}

if (!function_exists('al_render_research_rows')) {
  /**
   * variant:
   *  - 'coor' => coordinator research rows (shows "Year: 2025")
   *  - 'head' => head research rows (shows dept + year)
   */
  function al_render_research_rows(array $rows, string $variant = 'coor'): string {
    ob_start();

    if ($rows) {
      foreach ($rows as $L) {
        $badge = al_badge_for_action($L['action'] ?? '');
        $title = trim((string)($L['researchTitle'] ?? ''));
        $info  = $title !== '' ? $title : 'Untitled';
        $year  = (int)($L['researchYear'] ?? 0);

        $deptN = '';
        if ($variant === 'head') {
          $deptN = trim((string)($L['departmentName'] ?? ''));
        }
        ?>
        <tr>
          <td data-label="When" class="align-middle">
            <span class="text-muted"><i class="far fa-clock mr-1"></i><?= al_h($L['loggedAt'] ?? '') ?></span>
          </td>
          <td data-label="Action" class="align-middle text-center text-nowrap">
            <span class="badge badge-<?= al_h($badge) ?>"><?= al_h(strtoupper($L['action'] ?? '')) ?></span>
          </td>
          <td data-label="Details" class="text-muted align-middle"><?= al_h($L['details'] ?? '') ?></td>
          <td data-label="Research" class="align-middle">
            <div class="font-weight-bold"><?= al_h($info) ?></div>
            <div class="text-muted small">
              <?php if ($variant === 'head' && $deptN !== ''): ?>
                <span class="mr-2"><i class="fas fa-building mr-1"></i><?= al_h($deptN) ?></span>
              <?php endif; ?>

              <?php if ($year): ?>
                <?php if ($variant === 'coor'): ?>
                  <span class="mr-2"><i class="fas fa-calendar-alt mr-1"></i>Year: <?= (int)$year ?></span>
                <?php else: ?>
                  <span class="mr-2"><i class="fas fa-calendar-alt mr-1"></i><?= (int)$year ?></span>
                <?php endif; ?>
              <?php endif; ?>
            </div>
          </td>
        </tr>
        <?php
      }
    } else {
      ?>
      <tr>
        <td colspan="4" class="text-center text-muted py-4">
          <i class="fas fa-inbox fa-2x mb-2"></i>
          <div class="mt-1">No research logs found.</div>
        </td>
      </tr>
      <?php
    }

    return ob_get_clean();
  }
}

if (!function_exists('al_render_prev_next_pager')) {
  /**
   * Builds the same Prev/Page/Next pager you already use.
   * It will remove ajax=1 from links (so links stay “normal”).
   */
  function al_render_prev_next_pager(array $get, int $page, int $totalPages, string $pageKey = 'pageR'): string {
    if ($totalPages <= 1) return '';

    $qs = $get;
    unset($qs['ajax']); // keep links clean

    $prev = max(1, $page - 1);
    $next = min($totalPages, $page + 1);

    $qs[$pageKey] = $prev;
    $prevUrl = '?' . http_build_query($qs);

    $qs[$pageKey] = $next;
    $nextUrl = '?' . http_build_query($qs);

    ob_start();
    ?>
    <nav class="mt-3">
      <ul class="pagination justify-content-end mb-0">
        <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
          <a class="page-link" href="<?= $page <= 1 ? '#' : al_h($prevUrl) ?>" data-page="<?= (int)$prev ?>">Prev</a>
        </li>
        <li class="page-item disabled">
          <span class="page-link">Page <?= (int)$page ?> of <?= (int)$totalPages ?></span>
        </li>
        <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
          <a class="page-link" href="<?= $page >= $totalPages ? '#' : al_h($nextUrl) ?>" data-page="<?= (int)$next ?>">Next</a>
        </li>
      </ul>
    </nav>
    <?php
    return ob_get_clean();
  }
}
