<?php
/**
 * Smart Delta Polling + Cursor Pagination + CRM Context untuk Inbox Omnichannel WA.
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('wa.view');
require_once __DIR__ . '/../../includes/wa_omni.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

wa_omni_ensure_schema();
$uid     = (int) ($_SESSION['user_id'] ?? 0);
$cid     = active_company_id();
$sessMap = wa_omni_user_session_map($uid, $cid, true);

// Tutup lock session PHP sedini mungkin agar tidak memblokir request kirim paralel
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$db = db();
$sessions = array_values($sessMap);
$allowedSids = array_keys($sessMap);

$filterSid   = (int) ($_GET['session_id'] ?? 0);
$filterMode  = trim((string) ($_GET['filter'] ?? 'all'));
$filterTag   = trim((string) ($_GET['tag'] ?? ''));
$searchQ     = trim((string) ($_GET['q'] ?? ''));
$activeConvId = (int) ($_GET['conv_id'] ?? 0);
$sinceMsgId  = (int) ($_GET['since_msg_id'] ?? 0);
$beforeMsgId = (int) ($_GET['before_msg_id'] ?? 0);
$includeCrm  = ((string) ($_GET['include_crm'] ?? '0')) === '1';
$includeMeta = ((string) ($_GET['include_meta'] ?? '0')) === '1';
$markSeen    = ((string) ($_GET['mark_seen'] ?? '0')) === '1';

if (!$allowedSids) {
    echo json_encode([
        'ok'            => true,
        'sessions'      => [],
        'sla_overdue'   => 0,
        'unread_total'  => 0,
        'conversations' => [],
        'messages'      => [],
        'ack_updates'   => [],
        'quick_replies' => [],
        'server_time'   => date('Y-m-d H:i:s'),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// 0. Jika user membuka chat dengan hak balas & mark_seen=1, update viewing + reset unread_count
//    SEBELUM menghitung stat SLA/unread dan daftar percakapan agar badge langsung sinkron.
$rowA = null;
if ($activeConvId > 0) {
    $stA = $db->prepare("SELECT wc.*, ws.label AS session_label, ws.session_type, ws.status AS session_status,
            ws.phone_number AS session_phone, ua.full_name AS assigned_name
        FROM wa_conversations wc
        JOIN wa_sessions ws ON ws.id = wc.session_id
        LEFT JOIN users ua ON ua.id = wc.assigned_user_id
        WHERE wc.id = ? LIMIT 1");
    $stA->bind_param('i', $activeConvId);
    $stA->execute();
    $rowA = $stA->get_result()->fetch_assoc();
    $stA->close();

    if ($rowA && isset($sessMap[(int) $rowA['session_id']])) {
        $sessAccess = $sessMap[(int) $rowA['session_id']];
        $rowA['can_reply'] = (int) $sessAccess['access_can_reply'];
        if ($markSeen && $rowA['can_reply'] === 1) {
            $upV = $db->prepare('UPDATE wa_conversations SET viewing_user_id = ?, viewing_at = NOW(), unread_count = 0 WHERE id = ?');
            $upV->bind_param('ii', $uid, $activeConvId);
            $upV->execute();
            $upV->close();
            $rowA['unread_count'] = 0;
        }
        $rowA['is_pinned'] = (int) ($rowA['is_pinned'] ?? 0);
    } else {
        $rowA = null;
    }
}

$phAll = implode(',', array_fill(0, count($allowedSids), '?'));
$tyAll = str_repeat('i', count($allowedSids));

// 1. Hitung unread & SLA > 5 menit per session (hanya chat 1-on-1 non-grup agar grup koordinasi tidak memicu merah)
$statSql = "SELECT session_id,
        COALESCE(SUM(unread_count), 0) AS unread_total,
        COUNT(CASE WHEN status = 'open'
                    AND is_group = 0
                    AND last_inbound_at IS NOT NULL
                    AND (last_outbound_at IS NULL OR last_inbound_at > last_outbound_at)
                    AND last_inbound_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)
                   THEN 1 END) AS sla_overdue
    FROM wa_conversations
    WHERE session_id IN ({$phAll})
    GROUP BY session_id";
$stStat = $db->prepare($statSql);
$stStat->bind_param($tyAll, ...$allowedSids);
$stStat->execute();
$statRows = $stStat->get_result()->fetch_all(MYSQLI_ASSOC);
$stStat->close();

$statMap = [];
$globalUnread = 0;
$globalSla    = 0;
foreach ($statRows as $sr) {
    $sid = (int) $sr['session_id'];
    $u   = (int) $sr['unread_total'];
    $sla = (int) $sr['sla_overdue'];
    $statMap[$sid] = ['unread' => $u, 'sla_overdue' => $sla];
    $globalUnread += $u;
    $globalSla    += $sla;
}
foreach ($sessions as &$sItem) {
    $sid = (int) $sItem['id'];
    $sItem['unread_total'] = $statMap[$sid]['unread'] ?? 0;
    $sItem['sla_overdue']  = $statMap[$sid]['sla_overdue'] ?? 0;
    unset($sItem['qr_code']); // hemat bandwidth polling; QR hanya di pages/wa/sessions.php
}
unset($sItem);

// 2. Daftar percakapan kolom kiri
$querySids = ($filterSid > 0 && isset($sessMap[$filterSid])) ? [$filterSid] : $allowedSids;
$phQ = implode(',', array_fill(0, count($querySids), '?'));
$cWhere = ["wc.session_id IN ({$phQ})"];
$cTypes = str_repeat('i', count($querySids));
$cParams = $querySids;

if ($filterMode === 'resolved') {
    $cWhere[] = "wc.status = 'resolved'";
} else {
    if ($filterMode !== 'all') {
        $cWhere[] = "wc.status = 'open'";
    }
    if ($filterMode === 'mine') {
        $cWhere[] = 'wc.assigned_user_id = ?';
        $cTypes  .= 'i';
        $cParams[] = $uid;
    } elseif ($filterMode === 'unassigned') {
        $cWhere[] = 'wc.assigned_user_id IS NULL';
    } elseif ($filterMode === 'unread') {
        $cWhere[] = 'wc.unread_count > 0';
    } elseif ($filterMode === 'sla_overdue') {
        $cWhere[] = "wc.is_group = 0 AND wc.last_inbound_at IS NOT NULL AND (wc.last_outbound_at IS NULL OR wc.last_inbound_at > wc.last_outbound_at) AND wc.last_inbound_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)";
    } elseif ($filterMode === 'group') {
        $cWhere[] = 'wc.is_group = 1';
    }
}

if ($filterTag !== '') {
    $cWhere[] = 'FIND_IN_SET(?, wc.tags) > 0';
    $cTypes  .= 's';
    $cParams[] = $filterTag;
}

if ($searchQ !== '') {
    $like = '%' . $searchQ . '%';
    $cWhere[] = '(wc.contact_name LIKE ? OR wc.phone LIKE ? OR wc.last_message_preview LIKE ?)';
    $cTypes  .= 'sss';
    $cParams[] = $like;
    $cParams[] = $like;
    $cParams[] = $like;
}

$sqlConv = "SELECT wc.id, wc.company_id, wc.session_id, wc.remote_jid, wc.is_group, wc.phone, wc.contact_name,
        wc.passenger_id, wc.assigned_user_id, wc.status, wc.is_pinned, wc.pinned_at, wc.tags, wc.unread_count,
        wc.last_inbound_at, wc.last_outbound_at, wc.last_message_at, wc.last_message_preview, wc.last_sender_type,
        wc.viewing_user_id, wc.viewing_at,
        ws.label AS session_label, ws.session_type,
        ua.full_name AS assigned_name,
        uv.full_name AS viewing_name,
        TIMESTAMPDIFF(MINUTE, wc.last_inbound_at, NOW()) AS wait_minutes
    FROM wa_conversations wc
    JOIN wa_sessions ws ON ws.id = wc.session_id
    LEFT JOIN users ua ON ua.id = wc.assigned_user_id
    LEFT JOIN users uv ON uv.id = wc.viewing_user_id
    WHERE " . implode(' AND ', $cWhere) . "
    ORDER BY wc.is_pinned DESC, wc.pinned_at DESC, COALESCE(wc.last_message_at, wc.created_date) DESC, wc.id DESC
    LIMIT 120";
$stC = $db->prepare($sqlConv);
$stC->bind_param($cTypes, ...$cParams);
$stC->execute();
$convs = $stC->get_result()->fetch_all(MYSQLI_ASSOC);
$stC->close();

$nowUnix = time();
foreach ($convs as &$cv) {
    $cv['id']               = (int) $cv['id'];
    $cv['company_id']       = (int) $cv['company_id'];
    $cv['session_id']       = (int) $cv['session_id'];
    $cv['is_group']         = (int) $cv['is_group'];
    $cv['is_pinned']        = (int) ($cv['is_pinned'] ?? 0);
    $cv['passenger_id']     = $cv['passenger_id'] !== null ? (int) $cv['passenger_id'] : null;
    $cv['assigned_user_id'] = $cv['assigned_user_id'] !== null ? (int) $cv['assigned_user_id'] : null;
    $cv['unread_count']     = (int) $cv['unread_count'];
    $needsReply = ($cv['is_group'] === 0)
        && ($cv['status'] === 'open')
        && !empty($cv['last_inbound_at'])
        && (empty($cv['last_outbound_at']) || $cv['last_inbound_at'] > $cv['last_outbound_at']);
    $cv['needs_reply']  = $needsReply;
    $cv['wait_minutes'] = $needsReply ? max(0, (int) ($cv['wait_minutes'] ?? 0)) : 0;
    $cv['sla_overdue']  = $needsReply && $cv['wait_minutes'] >= 5;
    $vAt = !empty($cv['viewing_at']) ? strtotime((string) $cv['viewing_at']) : 0;
    $vUid = (int) ($cv['viewing_user_id'] ?? 0);
    if ($vUid <= 0 || $vUid === $uid || ($nowUnix - $vAt) > 25) {
        $cv['viewing_user_id'] = null;
        $cv['viewing_name']    = null;
    }
}
unset($cv);

// 3. Pesan + ack_updates + revoked_ids + reaction_updates + CRM untuk conversation aktif
$activeConv      = $rowA;
$messages        = [];
$ackUpdates      = [];
$revokedIds      = [];
$reactionUpdates = [];
$hasOlder        = false;
$crm             = null;

if ($activeConv !== null) {
        if ($sinceMsgId > 0) {
            // Delta polling: hanya pesan baru & update ack terbaru pesan keluar
            $stM = $db->prepare('SELECT * FROM wa_messages WHERE conversation_id = ? AND id > ? ORDER BY wa_timestamp ASC, id ASC LIMIT 80');
            $stM->bind_param('ii', $activeConvId, $sinceMsgId);
            $stM->execute();
            $messages = $stM->get_result()->fetch_all(MYSQLI_ASSOC);
            $stM->close();

            $stAck = $db->prepare("SELECT id, wa_message_id, ack_status, error_msg FROM wa_messages
                WHERE conversation_id = ? AND direction = 'out' AND msg_type <> 'note'
                ORDER BY id DESC LIMIT 30");
            $stAck->bind_param('i', $activeConvId);
            $stAck->execute();
            foreach ($stAck->get_result()->fetch_all(MYSQLI_ASSOC) as $ak) {
                $ackUpdates[] = [
                    'id'            => (int) $ak['id'],
                    'wa_message_id' => $ak['wa_message_id'] !== null ? (string) $ak['wa_message_id'] : null,
                    'ack_status'    => (string) $ak['ack_status'],
                    'error_msg'     => $ak['error_msg'] !== null ? (string) $ak['error_msg'] : null,
                ];
            }
            $stAck->close();

            $stRev = $db->prepare("SELECT id FROM wa_messages WHERE conversation_id = ? AND msg_type = 'deleted' ORDER BY id DESC LIMIT 40");
            $stRev->bind_param('i', $activeConvId);
            $stRev->execute();
            foreach ($stRev->get_result()->fetch_all(MYSQLI_ASSOC) as $rv) {
                $revokedIds[] = (int) $rv['id'];
            }
            $stRev->close();

            $stReact = $db->prepare("SELECT id, reactions_json FROM wa_messages
                WHERE conversation_id = ? AND msg_type <> 'deleted' AND reactions_json IS NOT NULL
                ORDER BY id DESC LIMIT 40");
            $stReact->bind_param('i', $activeConvId);
            $stReact->execute();
            foreach ($stReact->get_result()->fetch_all(MYSQLI_ASSOC) as $rc) {
                $reactionUpdates[] = [
                    'id'        => (int) $rc['id'],
                    'reactions' => wa_omni_decode_reactions($rc['reactions_json'] ?? null),
                ];
            }
            $stReact->close();
        } elseif ($beforeMsgId > 0) {
            $stCur = $db->prepare('SELECT wa_timestamp FROM wa_messages WHERE id = ? AND conversation_id = ? LIMIT 1');
            $stCur->bind_param('ii', $beforeMsgId, $activeConvId);
            $stCur->execute();
            $curTs = $stCur->get_result()->fetch_column();
            $stCur->close();

            if ($curTs !== false && $curTs !== null) {
                $curTsStr = (string) $curTs;
                $stM = $db->prepare('SELECT * FROM wa_messages
                    WHERE conversation_id = ? AND (wa_timestamp < ? OR (wa_timestamp = ? AND id < ?))
                    ORDER BY wa_timestamp DESC, id DESC LIMIT 41');
                $stM->bind_param('issi', $activeConvId, $curTsStr, $curTsStr, $beforeMsgId);
            } else {
                $stM = $db->prepare('SELECT * FROM wa_messages WHERE conversation_id = ? AND id < ? ORDER BY wa_timestamp DESC, id DESC LIMIT 41');
                $stM->bind_param('ii', $activeConvId, $beforeMsgId);
            }
            $stM->execute();
            $rawM = $stM->get_result()->fetch_all(MYSQLI_ASSOC);
            $stM->close();
            if (count($rawM) > 40) {
                $hasOlder = true;
                array_pop($rawM);
            }
            $messages = array_reverse($rawM);
        } else {
            $stM = $db->prepare('SELECT * FROM wa_messages WHERE conversation_id = ? ORDER BY wa_timestamp DESC, id DESC LIMIT 41');
            $stM->bind_param('i', $activeConvId);
            $stM->execute();
            $rawM = $stM->get_result()->fetch_all(MYSQLI_ASSOC);
            $stM->close();
            if (count($rawM) > 40) {
                $hasOlder = true;
                array_pop($rawM);
            }
            $messages = array_reverse($rawM);
        }

        foreach ($messages as &$m) {
            $m['id']        = (int) $m['id'];
            $m['media_url'] = wa_omni_media_url($m);
            $m['is_own']    = ((int) ($m['sender_user_id'] ?? 0) === $uid);
            $m['reactions'] = wa_omni_decode_reactions($m['reactions_json'] ?? null);
        }
        unset($m);

        if ($includeCrm) {
            $crm = wa_omni_crm_context($activeConvId, (int) $rowA['company_id']);
        }
}

$quickReplies = [];
$agents = [];
if ($includeMeta) {
    $compIds = array_values(array_unique(array_map(static fn($s) => (int) $s['company_id'], $sessions)));
    if ($compIds) {
        require_once __DIR__ . '/../../includes/wa_followup_service.php';
        foreach ($compIds as $cidSeed) {
            wa_followup_seed_quick_replies((int) $cidSeed);
        }
        $phC = implode(',', array_fill(0, count($compIds), '?'));
        $tyC = str_repeat('i', count($compIds));
        $stQr = $db->prepare("SELECT id, company_id, shortcut, title, body FROM wa_quick_replies WHERE company_id IN ({$phC}) AND is_active = 1 ORDER BY shortcut ASC");
        $stQr->bind_param($tyC, ...$compIds);
        $stQr->execute();
        $quickReplies = $stQr->get_result()->fetch_all(MYSQLI_ASSOC);
        $stQr->close();

        $supSql = is_super_admin() ? ' OR u.company_id IS NULL' : '';
        $stU = $db->prepare("SELECT DISTINCT u.id, u.full_name, u.username
            FROM users u
            LEFT JOIN user_companies uc ON uc.user_id = u.id AND uc.company_id IN ({$phC})
            WHERE u.is_active = 1 AND (u.company_id IN ({$phC}) OR uc.company_id IS NOT NULL{$supSql})
            ORDER BY u.full_name ASC");
        $tyU = $tyC . $tyC;
        $parU = array_merge($compIds, $compIds);
        $stU->bind_param($tyU, ...$parU);
        $stU->execute();
        $agents = $stU->get_result()->fetch_all(MYSQLI_ASSOC);
        $stU->close();
    }
}

echo json_encode([
    'ok'            => true,
    'sessions'      => $sessions,
    'unread_total'  => $globalUnread,
    'sla_overdue'   => $globalSla,
    'conversations' => $convs,
    'active_conv'   => $activeConv,
    'messages'      => $messages,
    'ack_updates'      => $ackUpdates,
    'revoked_ids'      => $revokedIds,
    'reaction_updates' => $reactionUpdates,
    'has_older'        => $hasOlder,
    'crm'           => $crm,
    'quick_replies' => $quickReplies,
    'agents'        => $agents,
    'preset_tags'   => wa_omni_preset_tags(),
    'server_time'   => date('Y-m-d H:i:s'),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
