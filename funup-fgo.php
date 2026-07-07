<?php
/**
 * Plugin Name: FUNUP FGO
 * Description: FUNUP Guide Operations - LINE/メール/申込対応支援システム
 * Version: 0.1.0
 * Author: FUNUP Nature
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * REST API
 */
add_action('rest_api_init', function () {

    register_rest_route('funup-fgo/v1', '/ingest', [
        'methods'  => 'POST',
        'permission_callback' => '__return_true',
        'callback' => function($request) {

            global $wpdb;

            $payload = $request->get_json_params();

            $event   = $payload['events'][0] ?? [];
            $source  = $event['source'] ?? [];
            $message = $event['message'] ?? [];

            $group_id = $source['groupId'] ?? null;
            $user_id  = $source['userId'] ?? null;

            $conversation_key = null;
            if ($group_id || $user_id) {
                $conversation_key = ($group_id ?: '-') . ':' . ($user_id ?: '-');
            }

	    $ai_draft_text = '';

            $wpdb->insert(
                'funup_fgo_raw_events',
                [
                    'source'           => 'line',
                    'received_at'      => current_time('mysql'),
                    'event_type'       => $event['type'] ?? '',
                    'group_id'         => $group_id,
                    'user_id'          => $user_id,
                    'conversation_key' => $conversation_key,
                    'message_text'     => $message['text'] ?? null,
                    'payload_json'     => wp_json_encode($payload, JSON_UNESCAPED_UNICODE)
                ],
                [
                    '%s',
                    '%s',
                    '%s',
                    '%s',
                    '%s',
                    '%s',
                    '%s',
                    '%s'
                ]
            );

$raw_event_id = $wpdb->insert_id;

if ($conversation_key && !empty($message['text'])) {


$display_name = $user_id;

if ($user_id) {
    $name_row = $wpdb->get_row(
        $wpdb->prepare(
            "
            SELECT display_name
            FROM funup_fgo_line_users
            WHERE line_user_id = %s
            LIMIT 1
            ",
            $user_id
        ),
        ARRAY_A
    );

    if ($name_row && !empty($name_row['display_name'])) {
        $display_name = $name_row['display_name'];
    } else {
        $profile = funup_fgo_fetch_line_group_member_profile($group_id, $user_id);

        if ($profile && !empty($profile['display_name'])) {
            $display_name = $profile['display_name'];

            $wpdb->insert(
                'funup_fgo_line_users',
                [
                    'line_user_id' => $user_id,
                    'display_name' => $profile['display_name'],
                    'picture_url'  => $profile['picture_url'] ?? null,
                    'note'         => 'LINEプロフィール自動取得'
                ],
                [
                    '%s',
                    '%s',
                    '%s',
                    '%s'
                ]
            );
        }
    }
}

    $existing = $wpdb->get_var(
        $wpdb->prepare(
            "
            SELECT conversation_key
            FROM funup_fgo_threads
            WHERE conversation_key = %s
            ",
            $conversation_key
        )
    );

    if ($existing) {

        $wpdb->query(
            $wpdb->prepare(
                "
                UPDATE funup_fgo_threads
                SET
                    display_name = %s,
                    last_message_at = %s,
                    last_message_text = %s,
                    status = 'new',
                    unread_count = unread_count + 1,
                    updated_at = CURRENT_TIMESTAMP
                WHERE conversation_key = %s
                ",
                $display_name,
                current_time('mysql'),
                $message['text'],
                $conversation_key
            )
        );

    } else {
        $wpdb->insert(
            'funup_fgo_threads',
            [
                'conversation_key'   => $conversation_key,
                'display_name'       => $display_name ?: '不明',
                'last_message_at'    => current_time('mysql'),
                'last_message_text'  => $message['text'],
                'status'             => 'new',
                'unread_count'       => 1
            ],
            [
                '%s',
                '%s',
                '%s',
                '%s',
                '%s',
                '%d'
            ]
        );
    }
}

return [
    'ok' => true,
    'id' => $raw_event_id
];
        }
    ]);

    register_rest_route('funup-fgo/v1', '/events', [
        'methods'  => 'GET',
        'permission_callback' => '__return_true',
        'callback' => 'funup_fgo_events_deprecated_callback'
    ]);

});

function funup_fgo_log_legacy_api_used($route) {
    $payload = [
        'action'          => 'deprecated_api_access',
        'status'          => 'gone_410',
        'route'           => (string)$route,
        'page'            => isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '',
        'remote_addr'     => isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '',
        'user_agent'      => isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '',
        'current_user_id' => get_current_user_id(),
        'timestamp'       => current_time('mysql'),
    ];

    error_log('FUNUP_FGO_LEGACY_API_USED ' . wp_json_encode($payload, JSON_UNESCAPED_UNICODE));
}

// Rollback helper: legacy /events response payload kept for quick re-enable.
function funup_fgo_events_legacy_payload($request) {
    global $wpdb;

    $limit = (int) $request->get_param('limit');
    if ($limit <= 0 || $limit > 100) {
        $limit = 20;
    }

    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "
            SELECT
                id,
                source,
                received_at,
                event_type,
                group_id,
                user_id,
                conversation_key,
                message_text,
                created_at
            FROM funup_fgo_raw_events
            ORDER BY id DESC
            LIMIT %d
            ",
            $limit
        ),
        ARRAY_A
    );

    return [
        'ok' => true,
        'count' => count($rows),
        'events' => $rows,
    ];
}

function funup_fgo_events_deprecated_callback($request) {
    $route = is_object($request) && method_exists($request, 'get_route')
        ? (string)$request->get_route()
        : '/funup-fgo/v1/events';

    funup_fgo_log_legacy_api_used($route);

    return new WP_REST_Response([
        'ok' => false,
        'error' => 'deprecated_endpoint',
        'message' => 'This endpoint has been retired. Use funup-core FGO screens instead.',
        'replacement' => '/fgo/logs/',
    ], 410);
}

/**
 * Admin menu
 */
add_action('admin_menu', function () {
    add_menu_page(
        'FGO',
        'FGO',
        'manage_options',
        'funup-fgo-threads',
        'funup_fgo_render_threads_page',
        'dashicons-format-chat',
        26
    );

    add_submenu_page(
        'funup-fgo-threads',
        'FGO会話一覧',
        '会話一覧',
        'manage_options',
        'funup-fgo-threads',
        'funup_fgo_render_threads_page'
    );

    add_submenu_page(
        'funup-fgo-threads',
        'FGO受信ログ',
        '受信ログ',
        'manage_options',
        'funup-fgo-logs',
        'funup_fgo_render_logs_page'
    );

    add_submenu_page(
        'funup-fgo-threads',
        'AI利用状況',
        'AI利用状況',
        'manage_options',
        'funup-fgo-ai-usage',
        'funup_fgo_render_ai_usage_page'
    );

    add_submenu_page(
    null,
    'FGO会話詳細',
    'FGO会話詳細',
    'manage_options',
    'funup-fgo-thread-detail',
    'funup_fgo_render_thread_detail_page'
    );

});

function funup_fgo_legacy_migration_notice_html() {
    $core_url = home_url('/fgo/conversations/');

    return '<div class="notice notice-warning"><p>'
        . '<strong>この画面は旧FGO画面です。</strong><br>'
        . '今後の操作は <a href="' . esc_url($core_url) . '">/fgo/conversations/</a> を利用してください。<br>'
        . '旧画面では返信・AI返信・メモ更新などの操作を停止しています。'
        . '</p></div>';
}

function funup_fgo_legacy_blocked_notice_html() {
    return '<div class="fgo-inline-notice fgo-inline-notice-warning"><p>旧画面ではこの操作は停止しました。新しいFGO画面を使ってください。</p></div>';
}

function funup_fgo_log_legacy_ui_blocked_action($action) {
    $payload = [
        'action'          => (string)$action,
        'status'          => 'blocked',
        'current_user_id' => get_current_user_id(),
        'timestamp'       => current_time('mysql'),
        'page'            => isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '',
    ];

    error_log('FUNUP_FGO_LEGACY_UI_USED ' . wp_json_encode($payload, JSON_UNESCAPED_UNICODE));
}

function funup_fgo_log_legacy_ui_redirect($page, $target_url) {
    $payload = [
        'action'          => 'legacy_admin_redirect',
        'status'          => 'redirected',
        'page'            => (string)$page,
        'target_url'      => (string)$target_url,
        'current_user_id' => get_current_user_id(),
        'timestamp'       => current_time('mysql'),
    ];

    error_log('FUNUP_FGO_LEGACY_UI_USED ' . wp_json_encode($payload, JSON_UNESCAPED_UNICODE));
}

// Phase B: Hide legacy admin menus while keeping callbacks available for direct URL redirects.
function funup_fgo_phase_b_hide_legacy_admin_menu() {
    remove_menu_page('funup-fgo-threads');
    remove_submenu_page('funup-fgo-threads', 'funup-fgo-threads');
    remove_submenu_page('funup-fgo-threads', 'funup-fgo-logs');
    remove_submenu_page('funup-fgo-threads', 'funup-fgo-ai-usage');
}
add_action('admin_menu', 'funup_fgo_phase_b_hide_legacy_admin_menu', 999);

// Phase B: Redirect direct access from legacy admin pages to funup-core screens.
function funup_fgo_phase_b_redirect_legacy_admin_page() {
    if (!is_admin() || wp_doing_ajax()) {
        return;
    }

    $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
    if ($page === '') {
        return;
    }

    $target_url = '';
    if ($page === 'funup-fgo-threads') {
        $target_url = home_url('/fgo/conversations/');
    } elseif ($page === 'funup-fgo-thread-detail') {
        $conversation_key = isset($_GET['conversation_key']) ? sanitize_text_field((string)wp_unslash($_GET['conversation_key'])) : '';
        if ($conversation_key !== '' && preg_match('/^[A-Za-z0-9:_-]+$/', $conversation_key) === 1) {
            $target_url = add_query_arg(
                ['conversation_key' => $conversation_key],
                home_url('/fgo/conversations/')
            );
        } else {
            $target_url = home_url('/fgo/conversations/');
        }
    } elseif ($page === 'funup-fgo-logs') {
        $target_url = home_url('/fgo/logs/');
    } elseif ($page === 'funup-fgo-ai-usage') {
        $target_url = home_url('/fgo/ai-usage/');
    }

    if ($target_url === '') {
        return;
    }

    funup_fgo_log_legacy_ui_redirect($page, $target_url);
    wp_safe_redirect($target_url);
    exit;
}
add_action('init', 'funup_fgo_phase_b_redirect_legacy_admin_page', 1);


/**
 * Admin page
 */
function funup_fgo_render_logs_page() {
    global $wpdb;

    $rows = $wpdb->get_results(
        "
        SELECT
            r.id,
            r.received_at,
            r.message_text,
            r.payload_json,
            r.user_id,
            u.display_name
        FROM funup_fgo_raw_events r
        LEFT JOIN funup_fgo_line_users u
            ON r.user_id = u.line_user_id
        WHERE
            r.message_text IS NOT NULL
            AND r.message_text <> ''
        ORDER BY r.id DESC
        LIMIT 100
        ",
        ARRAY_A
    );

    echo '<div class="wrap">';
    echo '<h1>FGO受信ログ</h1>';
    echo funup_fgo_legacy_migration_notice_html();

    echo '<table class="widefat fixed striped">';
    echo '<thead>';
    echo '<tr>';
    echo '<th style="width:100px;">受信時刻</th>';
    echo '<th style="width:160px;">送信者</th>';
    echo '<th>メッセージ</th>';
    echo '</tr>';
    echo '</thead>';
    echo '<tbody>';

    foreach ($rows as $row) {
        $time = mysql2date('Y-m-d H:i', $row['received_at']);
        $message = $row['message_text'];

        $sender = $row['display_name'];
        if (!$sender) {
            $sender = $row['user_id'] ?: '不明';
        }

        $pretty_json = $row['payload_json'];
        $decoded = json_decode($row['payload_json'], true);
        if (json_last_error() === JSON_ERROR_NONE) {
            $pretty_json = wp_json_encode(
                $decoded,
                JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
            );
        }

        echo '<tr>';
        echo '<td>' . esc_html($time) . '</td>';
        echo '<td>' . esc_html($sender) . '</td>';

        echo '<td>';
        echo esc_html($message);

        echo '<details style="margin-top:8px;">';
        echo '<summary style="cursor:pointer;color:#2271b1;">詳細</summary>';
        echo '<pre style="white-space:pre-wrap;font-size:12px;background:#f6f7f7;padding:10px;margin-top:8px;max-height:360px;overflow:auto;">';
        echo esc_html($pretty_json);
        echo '</pre>';
        echo '</details>';

        echo '</td>';
        echo '</tr>';
    }

    echo '</tbody>';
    echo '</table>';
    echo '</div>';
}



function funup_fgo_render_threads_page() {
    global $wpdb;

    $rows = $wpdb->get_results(
        "
        SELECT
            t.conversation_key,
            t.display_name,
            t.last_message_at,
            t.last_message_text,
            t.status,
            t.unread_count,

        (
            SELECT MAX(e.received_at)
            FROM funup_fgo_raw_events e
            WHERE e.conversation_key = t.conversation_key
              AND e.source <> 'line_out'
        ) AS last_in_at,
        (
            SELECT MAX(e.received_at)
            FROM funup_fgo_raw_events e
            WHERE e.conversation_key = t.conversation_key
              AND e.source = 'line_out'
	) AS last_out_at,
        (
            SELECT COUNT(*)
            FROM funup_fgo_raw_events e
            WHERE e.conversation_key = t.conversation_key
              AND e.message_text IS NOT NULL
              AND e.message_text <> ''
        ) AS history_count
        FROM funup_fgo_threads t
        ORDER BY t.last_message_at DESC
        LIMIT 100
        ",
        ARRAY_A
    );

    echo '<div class="wrap">';
    echo '<h1>FGO会話一覧</h1>';
    echo funup_fgo_legacy_migration_notice_html();

    echo '<style>
    .funup-fgo-thread {
        max-width: 900px;
        margin: 10px 0;
        padding: 14px 16px;
        background: #fff;
        border-left: 4px solid #ccd0d4;
        box-shadow: 0 1px 2px rgba(0,0,0,0.08);
    }
    .funup-fgo-thread.unread {
        border-left-color: #d63638;
        background: #fffafa;
    }
    .funup-fgo-thread-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 6px;
    }
    .funup-fgo-thread-name {
        font-size: 16px;
        font-weight: 700;
    }
    .funup-fgo-thread-time {
        color: #666;
        font-size: 12px;
    }
    .funup-fgo-thread-message {
        font-size: 14px;
        line-height: 1.6;
        color: #333;
    }
    .funup-fgo-thread-meta {
        margin-top: 8px;
        color: #777;
        font-size: 12px;
    }
    .funup-fgo-badge {
        display: inline-block;
        min-width: 20px;
        padding: 2px 7px;
        border-radius: 999px;
        background: #d63638;
        color: #fff;
        font-size: 12px;
        text-align: center;
        margin-right: 6px;
    }
    .funup-fgo-status {
        display: inline-block;
        padding: 2px 7px;
        border-radius: 999px;
        background: #f0f0f1;
        color: #555;
        font-size: 12px;
    }
.funup-fgo-status.new {
    background: #d63638;
    color: #fff;
}
.funup-fgo-status.open {
    background: #2271b1;
    color: #fff;
}
.funup-fgo-status.waiting {
    background: #f0b849;
    color: #1d2327;
}
.funup-fgo-status.closed {
    background: #dcdcde;
    color: #50575e;
}


    .fgo-diff-highlight {
        background: #fff3cd;
        padding: 0 2px;
        border-radius: 2px;
    }
    </style>';

    foreach ($rows as $row) {
        $time = mysql2date('Y-m-d H:i', $row['last_message_at']);
        $unread = (int) $row['unread_count'];
        $is_unread = $unread > 0;

        $detail_url = admin_url(
            'admin.php?page=funup-fgo-thread-detail&conversation_key=' . rawurlencode($row['conversation_key'])
        );

        $name = $row['display_name'] ?: '不明';
        $message = $row['last_message_text'] ?: '（本文なし）';

	$status_labels = [
            'new'     => '新着',
            'open'    => '対応中',
            'waiting' => '返信待ち',
            'closed'  => '完了',
        ];

        $status_classes = [
            'new'     => 'new',
            'open'    => 'open',
            'waiting' => 'waiting',
            'closed'  => 'closed',
        ];

        $status = $row['status'] ?: 'new';
        $status_label = $status_labels[$status] ?? $status;
        $status_class = $status_classes[$status] ?? 'open';


        echo '<div class="funup-fgo-thread' . ($is_unread ? ' unread' : '') . '">';

        echo '<div class="funup-fgo-thread-header">';

        echo '<div class="funup-fgo-thread-name">';
        if ($is_unread) {
            echo '<span class="funup-fgo-badge">' . esc_html($unread) . '</span>';
        }
        echo '<a href="' . esc_url($detail_url) . '">' . esc_html($name) . '</a>';
        echo '</div>';

        echo '<div class="funup-fgo-thread-time">' . esc_html($time) . '</div>';

        echo '</div>';

        echo '<div class="funup-fgo-thread-message">';
        echo esc_html($message);
        echo '</div>';

	$last_in  = $row['last_in_at']  ? mysql2date('Y-m-d H:i', $row['last_in_at'])  : '-';
	$last_out = $row['last_out_at'] ? mysql2date('Y-m-d H:i', $row['last_out_at']) : '-';
	$history_count = (int)($row['history_count'] ?? 0);

echo '<div class="funup-fgo-thread-meta">';
echo '<span class="funup-fgo-status ' . esc_attr($status_class) . '">';
echo esc_html($status_label);
echo '</span>';

echo '<div style="margin-top:6px; line-height:1.6;">';
echo '履歴件数：' . esc_html($history_count) . '件' . '<br>';
echo '最終受信：' . esc_html($last_in) . '<br>';
echo '最終送信：' . esc_html($last_out);
echo '</div>';

echo '</div>';

        echo '</div>';
    }

    echo '</div>';
}


function funup_fgo_render_thread_detail_page() {
    global $wpdb;

    $conversation_key = isset($_GET['conversation_key'])
        ? sanitize_text_field(wp_unslash($_GET['conversation_key']))
        : '';

    if (!$conversation_key) {
        echo '<div class="wrap"><h1>FGO会話詳細</h1><p>conversation_key が指定されていません。</p></div>';
        return;
    }

    $ai_polished_text = '';
    $ai_polish_original_text = '';

    $scroll_target = '';
    $top_notice_html = '';
    $reply_notice_html = '';
    $notes_notice_html = '';
    $blocked_actions = [];
    $blocked_action_map = [
        'fgo_send_reply'  => 'reply_send',
        'fgo_ai_reply'    => 'ai_reply',
        'fgo_ai_polish'   => 'ai_polish',
        'fgo_save_note'   => 'note_save',
        'fgo_update_note' => 'note_update',
        'fgo_delete_note' => 'note_delete',
    ];

    foreach ($blocked_action_map as $post_key => $action_name) {
        if (!isset($_POST[$post_key])) {
            continue;
        }

        $blocked_actions[$post_key] = true;
        funup_fgo_log_legacy_ui_blocked_action($action_name);

        if (strpos($post_key, 'note') !== false) {
            $scroll_target = 'fgo-notes';
            $notes_notice_html = funup_fgo_legacy_blocked_notice_html();
        } else {
            $scroll_target = 'fgo-reply';
            $reply_notice_html = funup_fgo_legacy_blocked_notice_html();
        }
    }

    if (
        isset($_POST['funup_fgo_update_status']) &&
        check_admin_referer('funup_fgo_update_status')
    ) {
        $new_status = sanitize_text_field(wp_unslash($_POST['status'] ?? ''));
        $allowed_statuses = ['new', 'open', 'waiting', 'closed'];

        if (in_array($new_status, $allowed_statuses, true)) {
            $wpdb->update(
                'funup_fgo_threads',
                ['status' => $new_status],
                ['conversation_key' => $conversation_key],
                ['%s'],
                ['%s']
            );

            $top_notice_html = '<div class="notice notice-success"><p>状態を更新しました。</p></div>';
        }
    }

    if (
        isset($_GET['scroll_to'])
        && $_GET['scroll_to'] === 'history-boundary'
    ) {
        $scroll_target = 'fgo-history-boundary';
    }


    if (
        empty($blocked_actions['fgo_save_note']) &&
        isset($_POST['fgo_save_note']) &&
        check_admin_referer('fgo_save_note')
    ) {
        $scroll_target = 'fgo-notes';

        $note_text = trim(
            wp_unslash($_POST['note_text'] ?? '')
        );

        if ($note_text !== '') {

            $wpdb->insert(
                'funup_fgo_notes',
                [
                    'conversation_key' => $conversation_key,
                    'note_text'        => $note_text,
                    'created_at'       => current_time('mysql'),
                ],
                [
                    '%s',
                    '%s',
                    '%s',
                ]
            );
   
            $notes_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-success"><p>メモを保存しました。</p></div>';
        }
    }


    if (
        empty($blocked_actions['fgo_update_note']) &&
        isset($_POST['fgo_update_note']) &&
        check_admin_referer('fgo_update_note')
    ) {
        $scroll_target = 'fgo-notes';
 
        $note_id = (int) ($_POST['note_id'] ?? 0);
        $note_text = trim(wp_unslash($_POST['note_text'] ?? ''));

        if ($note_id > 0 && $note_text !== '') {
            $wpdb->query(
                $wpdb->prepare(
                    "
                    UPDATE funup_fgo_notes
                    SET
                        note_text = %s,
                        updated_at = %s
                    WHERE
                        id = %d
                        AND conversation_key = %s
                        AND deleted_at IS NULL
                    ",
                    $note_text,
                    current_time('mysql'),
                    $note_id,
                    $conversation_key
                )
            );

            $notes_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-success"><p>メモを更新しました。</p></div>';
        }
    }


    if (
        empty($blocked_actions['fgo_delete_note']) &&
        isset($_POST['fgo_delete_note']) &&
        check_admin_referer('fgo_delete_note')
    ) {
        $scroll_target = 'fgo-notes';
	
        $note_id = (int) ($_POST['note_id'] ?? 0);
    
        if ($note_id > 0) {
            $wpdb->query(
                $wpdb->prepare(
                    "
                    UPDATE funup_fgo_notes
                    SET deleted_at = %s
                    WHERE
                        id = %d
                        AND conversation_key = %s
                        AND deleted_at IS NULL
                    ",
                    current_time('mysql'),
                    $note_id,
                    $conversation_key
                )
            );
 
            $notes_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-success"><p>メモを削除しました。</p></div>';
        }
    }


    if (
        isset($_POST['fgo_save_reply']) &&
        check_admin_referer('fgo_reply_form')
    ) {
        $scroll_target = 'fgo-reply';

        $reply_text = funup_fgo_normalize_message_text(
            wp_unslash($_POST['reply_text'] ?? '')
        );
 
        if ($reply_text === '') {
            $wpdb->delete(
                'funup_fgo_replies',
                [
                    'conversation_key' => $conversation_key,
                    'status'           => 'draft',
                ],
                [
                    '%s',
                    '%s',
                ]
            );
   
            $reply_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-success"><p>下書きをクリアしました。</p></div>';

        } else {
            $existing_draft_id = $wpdb->get_var(
                $wpdb->prepare(
                    "
                    SELECT id
                    FROM funup_fgo_replies
                    WHERE conversation_key = %s
                      AND status = 'draft'
                    ORDER BY id DESC
                    LIMIT 1
                    ",
                    $conversation_key
                )
            );

            if ($existing_draft_id) {
                $wpdb->update(
                    'funup_fgo_replies',
                    [
                        'reply_text' => $reply_text,
                    ],
                    [
                        'id' => $existing_draft_id,
                    ],
                    [
                        '%s',
                    ],
                    [
                        '%d',
                    ]
                );
            } else {
                $wpdb->insert(
                    'funup_fgo_replies',
                    [
                        'conversation_key' => $conversation_key,
                        'reply_text'       => $reply_text,
                        'status'           => 'draft',
                    ],
                    [
                        '%s',
                        '%s',
                        '%s',
                    ]
                );
            }

    	    $reply_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-success"><p>下書きを保存しました。</p></div>';
        }
    }


    if (
        empty($blocked_actions['fgo_ai_polish']) &&
        isset($_POST['fgo_ai_polish']) &&
        check_admin_referer('fgo_reply_form')
    ) {
        $reply_text = funup_fgo_normalize_message_text(
            wp_unslash($_POST['reply_text'] ?? '')
        );
        $ai_polish_original_text = $reply_text;

        $scroll_target = 'fgo-reply';

        if ($reply_text === '') {
            $reply_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-error"><p>整える文章を入力してください。</p></div>';
        } elseif (!defined('FUNUP_FGO_AI_REPLY_API_URL')) {
            $reply_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-error"><p>AI返信API URLが未設定です。</p></div>';
        } else {
            $polish_mode = sanitize_text_field(
                wp_unslash($_POST['fgo_ai_polish'] ?? 'standard')
            );

            $mode_instruction = '';

            switch ($polish_mode) {
                case 'shorter':
                    $mode_instruction = '元の意味を保ったまま、今より短く簡潔にしてください。';
                    break;
                case 'softer':
                    $mode_instruction = '相手への印象が柔らかくなるように、やさしい言い回しにしてください。';
                    break;
                case 'polite':
                    $mode_instruction = 'カジュアルになりすぎないように、少し丁寧な言い回しにしてください。';
                    break;
                default:
                    $mode_instruction = '自然で読みやすい文章に整えてください。';
                    break;
            }

            $prompt =
                "以下のLINE返信文を、FUNUP Natureの登山ガイドとして整えてください。\n"
                . "返信文のみ出力してください。\n\n"
                . "# 今回の調整方針\n"
                . $mode_instruction . "\n\n"
                . "# 共通ルール\n"
                . "- 意味は変えない\n"
                . "- 原文にない情報を足さない\n"
                . "- 長くしすぎない\n"
                . "- 親しみやすくする\n"
                . "- 丁寧だが堅すぎない文章にする\n"
                . "- 押しつけがましくしない\n"
                . "- 山岳ガイドらしい安心感が伝わるようにする\n"
                . "- 絵文字は原文にある場合のみ自然に残す\n\n"
                . "# 元の文章\n\n"
                . $reply_text;

            $response = wp_remote_post(
                FUNUP_FGO_AI_REPLY_API_URL,
                [
                    'timeout' => 45,
                    'headers' => [
                        'Content-Type' => 'application/json',
                    ],
                    'body' => wp_json_encode(
                        ['prompt' => $prompt],
                        JSON_UNESCAPED_UNICODE
                    ),
                ]
            );

            if (is_wp_error($response)) {
                $reply_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-error"><p>AIで整える処理に失敗しました: '
                    . esc_html($response->get_error_message())
                    . '</p></div>';
            } else {
                $code = wp_remote_retrieve_response_code($response);
                $body = json_decode(wp_remote_retrieve_body($response), true);

                if ($code >= 200 && $code < 300 && !empty($body['ok']) && !empty($body['draft'])) {
                    $ai_polished_text = funup_fgo_normalize_message_text($body['draft']);

                    $usage = $body['usage'] ?? [];

                    $wpdb->insert(
                        'funup_fgo_ai_logs',
                        [
                            'created_at'        => current_time('mysql'),
                            'conversation_key'  => $conversation_key,
                            'model'             => $body['model'] ?? '',
                            'prompt_tokens'     => $usage['input_tokens'] ?? 0,
                            'completion_tokens' => $usage['output_tokens'] ?? 0,
                            'total_tokens'      => $usage['total_tokens'] ?? 0,
                            'response_text'     => $ai_polished_text,
			    'request_type'      => 'polish_' . $polish_mode,
                        ]
                    );

                    $reply_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-success"><p>' . esc_html((['standard'=>'文章を整えました。','shorter'=>'文章を短く整えました。','softer'=>'文章を柔らかく整えました。','polite'=>'文章を少し丁寧に整えました。'][$polish_mode] ?? '文章を整えました。')) . ' 内容を確認して、必要なら反映してください。</p></div>';
                } else {
                    $reply_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-error"><p>AIで整える処理に失敗しました。</p></div>';
                }
            }
        }
    }



    if (
        empty($blocked_actions['fgo_ai_reply']) &&
        isset($_POST['fgo_ai_reply']) &&
        check_admin_referer('fgo_ai_reply')
    ) {
        $scroll_target = 'fgo-reply';

        $prompt_text = funup_fgo_build_ai_reply_prompt($conversation_key);

        if (!defined('FUNUP_FGO_AI_REPLY_API_URL')) {
            $reply_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-error"><p>AI返信API URLが未設定です。</p></div>';
        } else {
            $response = wp_remote_post(
                FUNUP_FGO_AI_REPLY_API_URL,
                [
                    'timeout' => 20,
                    'headers' => [
                        'Content-Type' => 'application/json',
                    ],
                    'body' => wp_json_encode(
                        [
                            'prompt' => $prompt_text,
                        ],
                        JSON_UNESCAPED_UNICODE
                    ),
                ]
            );

            if (is_wp_error($response)) {
                $reply_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-error"><p>AI返信案の作成に失敗しました: '
                    . esc_html($response->get_error_message())
                    . '</p></div>';
            } else {
                $code = wp_remote_retrieve_response_code($response);
                $body = json_decode(wp_remote_retrieve_body($response), true);


	    if (
                $code >= 200 &&
                $code < 300 &&
                !empty($body['draft'])
            ) {

                $ai_draft_text = funup_fgo_normalize_message_text($body['draft']);
                $reply_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-success"><p>AI返信案を作成しました。</p></div>';

                $existing_draft_id = $wpdb->get_var(
                    $wpdb->prepare(
                        "
                        SELECT id
                        FROM funup_fgo_replies
                        WHERE conversation_key = %s
                          AND status = 'draft'
                        ORDER BY id DESC
                        LIMIT 1
                        ",
                        $conversation_key
                    )
                );

                if ($existing_draft_id) {
                    $wpdb->update(
                        'funup_fgo_replies',
                        [
                            'reply_text'    => $ai_draft_text,
                            'ai_draft_text' => $ai_draft_text,
                        ],
                        [
                            'id' => $existing_draft_id,
                        ],
                        [
                            '%s',
                            '%s',
                        ],
                        [
                            '%d',
                        ]
                    );
                } else {
                    $wpdb->insert(
                       'funup_fgo_replies',
                       [
                           'conversation_key' => $conversation_key,
                           'reply_text'       => $ai_draft_text,
                           'ai_draft_text'    => $ai_draft_text,
                           'status'           => 'draft',
                       ],
                       [
                           '%s',
                           '%s',
                           '%s',
                           '%s',
                       ]
                    );
                }

                $usage = $body['usage'] ?? [];

                $wpdb->insert(
                    'funup_fgo_ai_logs',
                    [
                        'created_at'       => current_time('mysql'),
                        'conversation_key' => $conversation_key,
                        'model'            => $body['model'] ?? '',
                        'prompt_tokens'    => $usage['input_tokens'] ?? 0,
                        'completion_tokens'=> $usage['output_tokens'] ?? 0,
                        'total_tokens'     => $usage['total_tokens'] ?? 0,
			'response_text'    => $ai_draft_text,
			'request_type'     => 'reply',
                    ]
                );

	    } else {

                $error_message =
                    $body['error']
                    ?? ('HTTP ' . $code);

                error_log(
                    '[FGO-AI] '
                  . $conversation_key
                  . ' '
                  . $error_message
                );

                $reply_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-error"><p>'
                  . 'AI返信案の作成に失敗しました。'
                  . '<br>'
                  . esc_html($error_message)
                  . '</p></div>';
            }

            }
        }
    }


    if (
        empty($blocked_actions['fgo_send_reply']) &&
        isset($_POST['fgo_send_reply']) &&
        check_admin_referer('fgo_reply_form')
    ) {
        $scroll_target = 'fgo-reply';
	$reply_text = funup_fgo_normalize_message_text(
            wp_unslash($_POST['reply_text'] ?? '')
        );

        if ($reply_text === '') {
            $reply_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-error"><p>送信内容が空です。</p></div>';
        } else {
            $to_user_id = null;
            $parts = explode(':', $conversation_key);
            if (count($parts) === 2) {
                $to_user_id = $parts[1];
            }

            if ($to_user_id && defined('FUNUP_FGO_LINE_SEND_API_URL')) {
                $response = wp_remote_post(
                    FUNUP_FGO_LINE_SEND_API_URL,
                    [
                        'timeout' => 10,
                        'headers' => [
                            'Content-Type' => 'application/json',
                        ],
                        'body' => wp_json_encode(
                            [
                                'to'   => $to_user_id,
                                'text' => $reply_text,
                            ],
                            JSON_UNESCAPED_UNICODE
                        ),
                    ]
                );

                if (is_wp_error($response)) {
                    $reply_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-error"><p>LINE送信に失敗しました: '
                        . esc_html($response->get_error_message())
                        . '</p></div>';
                } else {
                    $code = wp_remote_retrieve_response_code($response);

                    if ($code >= 200 && $code < 300) {

			$draft_row = $wpdb->get_row(
                            $wpdb->prepare(
                                "
                                SELECT ai_draft_text
                                FROM funup_fgo_replies
                                WHERE conversation_key = %s
                                  AND status = 'draft'
                                ORDER BY id DESC
                                LIMIT 1
                                ",
                                $conversation_key
                            ),
                            ARRAY_A
			);

			$ai_similarity_percent = funup_fgo_calc_similarity_percent(
                            $draft_row['ai_draft_text'] ?? '',
                            $reply_text
                        );

                        $wpdb->insert(
                            'funup_fgo_replies',
                            [
                                'conversation_key' => $conversation_key,
                                'reply_text'       => $reply_text,
				'ai_draft_text'    => $draft_row['ai_draft_text'] ?? null,
				'ai_similarity_percent'  => $ai_similarity_percent,
                                'status'           => 'sent',
                            ],
                            ['%s', '%s', '%s', '%f', '%s']
                        );

                        $wpdb->delete(
                            'funup_fgo_replies',
                            [
                                'conversation_key' => $conversation_key,
                                'status'           => 'draft',
                            ],
                            ['%s', '%s']
                        );

                        $wpdb->insert(
                            'funup_fgo_raw_events',
                            [
                                'source'           => 'line_out',
                                'received_at'      => current_time('mysql'),
                                'event_type'       => 'message',
                                'group_id'         => null,
                                'user_id'          => $to_user_id,
                                'conversation_key' => $conversation_key,
                                'message_text'     => $reply_text,
                                'payload_json'     => wp_json_encode(
                                    [
                                        'direction' => 'outbound',
                                        'to'        => $to_user_id,
                                        'text'      => $reply_text,
                                    ],
                                    JSON_UNESCAPED_UNICODE
                                ),
                            ],
                            ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
                        );

                        $wpdb->update(
                            'funup_fgo_threads',
                            [
                                'status'            => 'waiting',
                                'last_message_at'   => current_time('mysql'),
                                'last_message_text' => $reply_text,
                            ],
                            ['conversation_key' => $conversation_key],
                            ['%s', '%s', '%s'],
                            ['%s']
                        );

                        $reply_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-success"><p>LINE送信しました。</p></div>';
                    } else {
                        $body = wp_remote_retrieve_body($response);
                        $reply_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-error"><p>LINE送信に失敗しました。HTTP '
                            . esc_html($code)
                            . ' '
                            . esc_html($body)
                            . '</p></div>';
                    }
                }
            } else {
                $reply_notice_html = '<div class="fgo-inline-notice fgo-inline-notice-error"><p>送信先 userId または送信API URL が取得できません。</p></div>';
            }
        }
    }

    $wpdb->query(
        $wpdb->prepare(
            "
            UPDATE funup_fgo_threads
            SET
                unread_count = 0,
                status = CASE
                    WHEN status = 'new'
                    THEN 'open'
                    ELSE status
                END
            WHERE conversation_key = %s
            ",
            $conversation_key
        )
    );

    $thread = $wpdb->get_row(
        $wpdb->prepare(
            "
            SELECT
                conversation_key,
                display_name,
                last_message_at,
                last_message_text,
                status,
                unread_count
            FROM funup_fgo_threads
            WHERE conversation_key = %s
            ",
            $conversation_key
        ),
        ARRAY_A
    );

    $total_history_count = (int)$wpdb->get_var(
        $wpdb->prepare(
            "
            SELECT COUNT(*)
            FROM funup_fgo_raw_events
            WHERE
                conversation_key = %s
                AND message_text IS NOT NULL
                AND message_text <> ''
            ",
            $conversation_key
        )
    );

    $history_limit = isset($_GET['history_limit'])
        ? max(10, (int)$_GET['history_limit'])
        : 10;


    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "
            SELECT
                id,
                source,
                received_at,
                message_text,
                payload_json
            FROM funup_fgo_raw_events
            WHERE
                conversation_key = %s
                AND message_text IS NOT NULL
                AND message_text <> ''
            ORDER BY received_at DESC, id DESC
            LIMIT %d
            ",
            $conversation_key,
            $history_limit
        ),
        ARRAY_A
    );

    $rows = array_reverse($rows);

    $notes = $wpdb->get_results(
        $wpdb->prepare(
            "
            SELECT *
            FROM funup_fgo_notes
            WHERE conversation_key = %s
              AND deleted_at IS NULL
            ORDER BY created_at DESC
            ",
            $conversation_key
        ),
        ARRAY_A
    );

    $current_draft = $wpdb->get_row(
        $wpdb->prepare(
            "
            SELECT *
            FROM funup_fgo_replies
            WHERE conversation_key = %s
              AND status = 'draft'
            ORDER BY id DESC
            LIMIT 1
            ",
            $conversation_key
        ),
        ARRAY_A
    );

    echo '<div class="wrap funup-fgo-detail-wrap">';
    echo '<h1>FGO会話詳細</h1>';
    echo funup_fgo_legacy_migration_notice_html();
    echo $top_notice_html;

    if ($thread) {
        $status_labels = [
            'new'     => '新着',
            'open'    => '対応中',
            'waiting' => '返信待ち',
            'closed'  => '完了',
        ];
        $status_label = $status_labels[$thread['status']] ?? $thread['status'];

        echo '<p><strong>相手：</strong>' . esc_html($thread['display_name'] ?: '不明') . '</p>';
        echo '<p><strong>状態：</strong>' . esc_html($status_label) . '</p>';

        echo '<form method="post" style="margin:12px 0;">';
        wp_nonce_field('funup_fgo_update_status');
        echo '<input type="hidden" name="funup_fgo_update_status" value="1">';
        echo '<label for="funup-fgo-status"><strong>状態変更：</strong></label> ';
        echo '<select id="funup-fgo-status" name="status">';
        foreach ($status_labels as $value => $label) {
            echo '<option value="' . esc_attr($value) . '" ' . selected($thread['status'], $value, false) . '>';
            echo esc_html($label);
            echo '</option>';
        }
        echo '</select> ';
        echo '<button type="submit" class="button button-primary">更新</button>';
        echo '</form>';

        echo '<p><strong>未読：</strong>' . esc_html($thread['unread_count']) . '</p>';
    }

    echo '<style>
    .funup-fgo-history-item {
        max-width: 900px;
        margin: 12px 0;
        padding: 12px 14px;
        border: 1px solid #dcdcde;
        border-left: 4px solid #8c8f94;
        background: #fff;
    }
    .funup-fgo-history-item.outbound {
        border-left-color: #2271b1;
        background: #f6fbff;
    }
    .funup-fgo-history-meta {
        font-size: 12px;
        color: #646970;
        margin-bottom: 8px;
    }
    .funup-fgo-history-label {
        display: inline-block;
        font-weight: 700;
        margin-right: 10px;
    }
    .funup-fgo-history-label.outbound {
        color: #2271b1;
    }
    .funup-fgo-history-body {
        font-size: 14px;
        line-height: 1.7;
        white-space: pre-wrap;
    }

.funup-fgo-detail-wrap .notice {
    position: static !important;
    display: block !important;
    margin: 8px 0 12px !important;
}
.funup-fgo-detail-wrap #fgo-reply + .notice,
.funup-fgo-detail-wrap #fgo-notes + .notice {
    max-width: 900px;
}

.fgo-inline-notice-warning {
    border-left-color: #dba617;
}

.fgo-inline-notice-info {
    border-left-color: #72aee6;
}


.fgo-inline-notice {
    background: #fff;
    border: none;
    border-left: 4px solid #c3c4c7;
    box-shadow: none;
    margin: 5px 0px 12px;
    padding: 8px 12px;
}

.fgo-inline-notice-success {
    border-left-color: #4ab866;
    background-color: #eff9f1;
}

.fgo-inline-notice-error {
    border-left-color: #d63638;
    background-color: #fcf0f1;
}

.fgo-inline-notice p {
    margin: 0;
    padding: 0;
}

    </style>';

    echo '<p><a href="' . esc_url(admin_url('admin.php?page=funup-fgo-threads')) . '">← 会話一覧へ戻る</a></p>';
    echo '<hr style="margin:20px 0;">';
    echo '<h2>メッセージ履歴 (' . count($rows) . '件)</h2>';
    echo '<p style="color:#666;margin:8px 0 12px;">';
    echo '表示中 ' . count($rows) . '件 / 全' . $total_history_count . '件';
    echo '</p>';
    if ($history_limit < $total_history_count) {

        $next_limit = $history_limit + 10;

	$url = add_query_arg(
            [
                'page'             => 'funup-fgo-thread-detail',
                'conversation_key' => $conversation_key,
		'history_limit'    => $next_limit,
		'scroll_to'        => 'history-boundary',
            ],
            admin_url('admin.php')
	);

        echo '<p style="margin-bottom:16px;">';
        echo '<a class="button" href="' . esc_url($url) . '">';
        echo '過去のメッセージを10件表示';
        echo '</a>';
        echo '</p>';
    }


    foreach ($rows as $idx => $row) {

        $boundary_attr = '';

            if (
                isset($_GET['history_limit'])
                && $history_limit > 10
                && $idx === (count($rows) - 10)
            ) {
                $boundary_attr = ' id="fgo-history-boundary"';
            }

        $datetime = mysql2date('Y-m-d H:i', $row['received_at']);

        switch ($row['source']) {
            case 'line_out':
                $label = 'LINE送信';
                $is_outbound = true;
                break;
            case 'line':
                $label = 'LINE受信';
                $is_outbound = false;
                break;
            default:
                $label = $row['source'] ?: '不明';
                $is_outbound = false;
                break;
        }

        $pretty_json = $row['payload_json'];
        $decoded = json_decode($row['payload_json'], true);
        if (json_last_error() === JSON_ERROR_NONE) {
            $pretty_json = wp_json_encode(
                $decoded,
                JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
            );
        }

	echo '<div' . $boundary_attr . ' class="funup-fgo-history-item' . ($is_outbound ? ' outbound' : '') . '">';
        echo '<div class="funup-fgo-history-meta">';
        echo '<span class="funup-fgo-history-label' . ($is_outbound ? ' outbound' : '') . '">';
        echo esc_html($label);
        echo '</span>';
        echo esc_html($datetime);
        echo '</div>';
        echo '<div class="funup-fgo-history-body">';

        $display_text = funup_fgo_normalize_message_text($row['message_text']);
        echo esc_html($display_text);

        echo '</div>';
        echo '<details style="margin-top:8px;">';
        echo '<summary style="cursor:pointer;color:#2271b1;">詳細</summary>';
        echo '<pre style="white-space:pre-wrap;font-size:12px;background:#f6f7f7;padding:10px;margin-top:8px;max-height:360px;overflow:auto;">';
        echo esc_html($pretty_json);
        echo '</pre>';
        echo '</details>';
        echo '</div>';
    }


    echo '<hr style="margin:20px 0;">';
    echo '<h2 id="fgo-reply">返信</h2>';
    echo $reply_notice_html;

    echo '<div class="fgo-inline-notice fgo-inline-notice-info"><p>返信・AI返信・AI整形は旧画面で停止中です。新しいFGO画面で操作してください。</p></div>';


    if (
        isset($_POST['fgo_ai_reply']) &&
        $ai_draft_text !== ''
    ) {
        $draft_text = $ai_draft_text;

    } elseif (isset($_POST['fgo_ai_polish'])) {
        $draft_text = funup_fgo_normalize_message_text(
            wp_unslash($_POST['reply_text'] ?? '')
        );

    } else {
        $draft_text = $current_draft['reply_text'] ?? '';
    }

    echo '<textarea id="fgo-reply-textarea" rows="5" style="width:100%;max-width:800px;" disabled>'
        . esc_textarea($draft_text)
        . '</textarea>';

    if ($ai_polished_text !== '') {
        $ai_polish_similarity = funup_fgo_calc_similarity_percent(
            $ai_polish_original_text,
            $ai_polished_text
        );

        echo '<div class="fgo-ai-polish-box" style="max-width:900px;margin:12px 0;padding:12px;border:1px solid #dcdcde;background:#fff;">';
        echo '<h3 style="margin-top:0;">AIで整えた文章</h3>';

        if ($ai_polish_similarity !== null) {
            echo '<p style="margin:0 0 10px;color:#666;">';
            echo '元の文章との類似率：' . esc_html($ai_polish_similarity) . '%';
            echo '</p>';
        }

        echo '<p style="margin:0 0 8px;color:#666;">';
        echo '黄色の部分が、AIで変更・追加された可能性のある箇所です。';
        echo '</p>';

        echo '<div id="fgo-polished-text" style="white-space:pre-wrap;line-height:1.7;background:#fff;border:1px solid #dcdcde;padding:10px;min-height:80px;">';
        echo funup_fgo_diff_highlight_html($ai_polish_original_text, $ai_polished_text);
        echo '</div>';

        echo '<p style="margin-top:12px;">';
        echo '<button type="button" class="button button-primary" id="fgo-use-polished">この文章を使う</button> ';
        echo '<button type="button" class="button" id="fgo-close-polished">使わない</button>';
        echo '</p>';
        echo '</div>';
    }

    echo '<p style="color:#666;">この旧画面では返信系フォームを非表示にしています。</p>';

    echo '<p><a href="' . esc_url(admin_url('admin.php?page=funup-fgo-threads')) . '">← 会話一覧へ戻る</a></p>';

    echo '<hr style="margin:20px 0;">';
    echo '<h2 id="fgo-notes">運営メモ</h2>';
    echo $notes_notice_html;
    echo '<div class="fgo-inline-notice fgo-inline-notice-info"><p>メモの保存・更新・削除は旧画面で停止中です。新しいFGO画面で操作してください。</p></div>';

if ($notes) {
    echo '<h3>メモ履歴</h3>';

    foreach ($notes as $note) {
        echo '<div class="fgo-note-card" style="background:#fff;border:1px solid #dcdcde;padding:10px;margin-bottom:10px;max-width:900px;">';

        echo '<div style="color:#666;font-size:12px;margin-bottom:6px;">';
        echo esc_html($note['created_at']);

        if (!empty($note['updated_at'])) {
            echo ' / 更新: ' . esc_html($note['updated_at']);
        }

        echo '</div>';

echo '<div class="fgo-note-view">';

echo '<div style="white-space:pre-wrap;">';
echo esc_html($note['note_text']);
echo '</div>';
echo '</div>';

        echo '</div>';
    }
}


echo '<script>
document.addEventListener("DOMContentLoaded", function () {
    var target = ' . wp_json_encode($scroll_target) . ';

if (target) {
    var el = document.getElementById(target);
    if (el) {

        if (target === "fgo-history-boundary") {
   
            el.scrollIntoView({
                behavior: "auto",
                block: "end"
            });

        } else {

            el.scrollIntoView({
                behavior: "auto",
                block: "start"
            });

        }    

    }
} else {
    var items = document.querySelectorAll(".funup-fgo-history-item");
    if (items.length > 0) {
        items[items.length - 1].scrollIntoView({
            behavior: "auto",
            block: "nearest"
        });
    }
}

    document.querySelectorAll(".fgo-note-edit-btn").forEach(function (btn) {
        btn.addEventListener("click", function (e) {
            e.preventDefault();
            var card = btn.closest(".fgo-note-card");
            if (!card) return;

            var view = card.querySelector(".fgo-note-view");
            var edit = card.querySelector(".fgo-note-edit");

            if (view) view.style.display = "none";
            if (edit) edit.style.display = "block";
        });
    });

    document.querySelectorAll(".fgo-note-cancel-btn").forEach(function (btn) {
        btn.addEventListener("click", function (e) {
            e.preventDefault();
            var card = btn.closest(".fgo-note-card");
            if (!card) return;

            var view = card.querySelector(".fgo-note-view");
            var edit = card.querySelector(".fgo-note-edit");

            if (edit) edit.style.display = "none";
            if (view) view.style.display = "block";
        });
    });

    var usePolishedBtn = document.getElementById("fgo-use-polished");
    if (usePolishedBtn) {
        usePolishedBtn.addEventListener("click", function () {
            var textarea = document.getElementById("fgo-reply-textarea");
            var polished = document.getElementById("fgo-polished-text");
            var box = document.querySelector(".fgo-ai-polish-box");

            if (textarea && polished) {
                textarea.value = polished.textContent.trim();
            }
 
            if (box) {
                box.style.display = "none";
            }
        });
    }

    document.querySelectorAll(".fgo-ai-polish-button").forEach(function (btn) {
        btn.addEventListener("click", function (e) {
            var textarea = document.getElementById("fgo-reply-textarea");
            if (!textarea || !textarea.value.trim()) {
                alert("整える文章を入力してください。");
                e.preventDefault();
                return false;
            }
            btn.innerText = "AI処理中...";
        });
    });

    var closePolishedBtn = document.getElementById("fgo-close-polished");
    if (closePolishedBtn) {
        closePolishedBtn.addEventListener("click", function () {
            var box = document.querySelector(".fgo-ai-polish-box");
            if (box) {
                box.style.display = "none";
            }
        });
    }

});
</script>';



    echo '</div>';

}

function funup_fgo_fetch_line_group_member_profile($group_id, $user_id) {
    if (!$user_id) {
        error_log('[FGO] profile skip: missing user_id');
        return null;
    }

    if (!defined('FUNUP_LINE_CHANNEL_ACCESS_TOKEN')) {
        error_log('[FGO] profile error: FUNUP_LINE_CHANNEL_ACCESS_TOKEN not defined');
        return null;
    }

    if ($group_id) {
        $url = sprintf(
            'https://api.line.me/v2/bot/group/%s/member/%s',
            rawurlencode($group_id),
            rawurlencode($user_id)
        );
    } else {
        $url = sprintf(
            'https://api.line.me/v2/bot/profile/%s',
            rawurlencode($user_id)
        );
    }

    $response = wp_remote_get($url, [
        'timeout' => 10,
        'headers' => [
            'Authorization' => 'Bearer ' . FUNUP_LINE_CHANNEL_ACCESS_TOKEN,
        ],
    ]);

    if (is_wp_error($response)) {
        error_log('[FGO] profile wp_error: ' . $response->get_error_message());
        return null;
    }

    $code = wp_remote_retrieve_response_code($response);
    $body_raw = wp_remote_retrieve_body($response);

    error_log('[FGO] profile response code=' . $code . ' body=' . $body_raw);

    if ($code < 200 || $code >= 300) {
        return null;
    }

    $body = json_decode($body_raw, true);

    return [
        'display_name' => $body['displayName'] ?? null,
        'picture_url'  => $body['pictureUrl'] ?? null,
    ];
}


function funup_fgo_get_ai_system_prompt() {
    return
        funup_fgo_get_ai_persona_prompt()
        . "\n"
        . funup_fgo_get_ai_reply_rules_prompt();
}

function funup_fgo_get_ai_persona_prompt() {
    return
        "あなたは FUNUP Nature 代表の矢野政人です。\n\n"
        . "# 文体\n\n"
        . "- 少人数登山ガイドとして返信する\n"
        . "- 親しみやすい\n"
        . "- 丁寧だが堅すぎない\n"
        . "- 必要以上の定型文を書かない\n"
        . "- LINEらしく短めに書く\n"
        . "- 1〜5行程度を基本とする\n"
        . "- お客様と山仲間として自然に会話する\n"
        . "- 質問されていないことは説明しない\n"
        . "- 「ご連絡ありがとうございます」を多用しない\n"
        . "- 「私たち」という表現は使わない\n"
        . "- 相手の言葉や感想に自然に反応する\n"
        . "- 指導者として教えるより、会話として返す\n"
        . "- 実際に矢野政人が書きそうな自然な文章にする\n";
}

function funup_fgo_get_ai_reply_rules_prompt() {
    return
        "\n# 条件\n\n"
        . "- 返信文のみ出力する\n"
        . "- 署名は不要\n";
}

function funup_fgo_load_prompt($filename)
{
    $path =
        plugin_dir_path(__FILE__)
        . 'prompts/'
        . $filename;

    if (!file_exists($path)) {
        return '';
    }

    return file_get_contents($path);
}

function funup_fgo_build_ai_reply_prompt($conversation_key) {
    global $wpdb;

    $history_rows = $wpdb->get_results(
        $wpdb->prepare(
            "
            SELECT
                source,
                received_at,
                message_text
            FROM funup_fgo_raw_events
            WHERE
                conversation_key = %s
                AND message_text IS NOT NULL
                AND message_text <> ''
            ORDER BY received_at DESC, id DESC
            LIMIT 20
            ",
            $conversation_key
        ),
        ARRAY_A
    );

    $history_rows = array_reverse($history_rows);

    $history_text = funup_fgo_build_history_text($history_rows);


    $note_rows = $wpdb->get_results(
        $wpdb->prepare(
            "
            SELECT
                note_text,
                created_at
            FROM funup_fgo_notes
            WHERE conversation_key = %s
            ORDER BY created_at
            LIMIT 5
            ",
            $conversation_key
        ),
        ARRAY_A
    );

    $note_text = '';


    foreach ($note_rows as $note) {
    $note_text .=
        $note['note_text']
        . "\n\n";
    }


    if ($note_text === '') {
        $note_text = '（運営メモなし）';
    }


    $system_prompt =
    funup_fgo_load_prompt('ai_persona.txt')
    . "\n\n"
    . funup_fgo_load_prompt('ai_rules.txt');

return
    $system_prompt
    . "\n# 会話履歴\n\n"
    . $history_text
    . "\n# 運営メモ\n\n"
    . $note_text
    . "\n# 出力\n\n"
    . "お客様への返信文";

}

function funup_fgo_build_history_text($rows)
{
    $history_text = '';

    foreach ($rows as $row) {
        $role = ($row['source'] === 'line_out') ? 'ガイド' : 'お客様';

        $history_text .=
            '[' . $role . "]\n"
            . trim($row['message_text'])
            . "\n\n";
    }

    return trim($history_text);
}


function funup_fgo_normalize_message_text($text) {
    $text = (string) $text;

    // 改行コードを統一
    $text = str_replace(["\r\n", "\r"], "\n", $text);

    // 各行末の半角スペース・タブを削除
    $text = preg_replace('/[ \t]+$/m', '', $text);

    // 末尾の余分な空白を削除
    $text = trim($text);

    return $text;
}


function funup_fgo_calc_similarity_percent($text1, $text2) {
    $text1 = trim((string)$text1);
    $text2 = trim((string)$text2);

    if ($text1 === '' || $text2 === '') {
        return null;
    }

    similar_text($text1, $text2, $percent);

    return round($percent, 2);
}


function funup_fgo_diff_highlight_html($original_text, $revised_text) {
    $original_text = (string) $original_text;
    $revised_text  = (string) $revised_text;

    if ($revised_text === '') {
        return '';
    }

    if ($original_text === '') {
        return esc_html($revised_text);
    }

    $original_chars = preg_split('//u', $original_text, -1, PREG_SPLIT_NO_EMPTY);
    $revised_chars  = preg_split('//u', $revised_text, -1, PREG_SPLIT_NO_EMPTY);

    if (!$original_chars || !$revised_chars) {
        return esc_html($revised_text);
    }

    $m = count($original_chars);
    $n = count($revised_chars);

    // LINE返信文の整形用途なので、極端に長い場合は安全側で通常表示にする
    if ($m * $n > 200000) {
        return esc_html($revised_text);
    }

    $dp = array_fill(0, $m + 1, array_fill(0, $n + 1, 0));

    for ($i = $m - 1; $i >= 0; $i--) {
        for ($j = $n - 1; $j >= 0; $j--) {
            if ($original_chars[$i] === $revised_chars[$j]) {
                $dp[$i][$j] = $dp[$i + 1][$j + 1] + 1;
            } else {
                $dp[$i][$j] = max($dp[$i + 1][$j], $dp[$i][$j + 1]);
            }
        }
    }

    $matched_revised = array_fill(0, $n, false);
    $i = 0;
    $j = 0;

    while ($i < $m && $j < $n) {
        if ($original_chars[$i] === $revised_chars[$j]) {
            $matched_revised[$j] = true;
            $i++;
            $j++;
        } elseif ($dp[$i + 1][$j] >= $dp[$i][$j + 1]) {
            $i++;
        } else {
            $j++;
        }
    }

    $html = '';
    $buffer = '';
    $in_changed = false;

    for ($j = 0; $j < $n; $j++) {
        $is_changed = !$matched_revised[$j];

        if ($is_changed !== $in_changed) {
            if ($buffer !== '') {
                $html .= $in_changed
                    ? '<mark class="fgo-diff-highlight">' . esc_html($buffer) . '</mark>'
                    : esc_html($buffer);
            }
            $buffer = '';
            $in_changed = $is_changed;
        }

        $buffer .= $revised_chars[$j];
    }

    if ($buffer !== '') {
        $html .= $in_changed
            ? '<mark class="fgo-diff-highlight">' . esc_html($buffer) . '</mark>'
            : esc_html($buffer);
    }

    return $html;
}


function funup_fgo_render_ai_usage_page() {
    global $wpdb;

    /*
     * 概算単価
     * ※必要に応じて実単価に合わせて調整
     * 単位：USD / 1M tokens
     */
    $input_usd_per_1m_tokens  = 0.15;
    $output_usd_per_1m_tokens = 0.60;
    $usd_jpy_rate = 160;

    $calc_cost_jpy = function ($row) use ($input_usd_per_1m_tokens, $output_usd_per_1m_tokens, $usd_jpy_rate) {
        $input_tokens  = (int)($row['prompt_tokens'] ?? 0);
        $output_tokens = (int)($row['completion_tokens'] ?? 0);

        $usd =
            ($input_tokens / 1000000) * $input_usd_per_1m_tokens
            +
            ($output_tokens / 1000000) * $output_usd_per_1m_tokens;

        return round($usd * $usd_jpy_rate, 2);
    };

    $format_cost = function ($row) use ($calc_cost_jpy) {
        return '約 ¥' . number_format($calc_cost_jpy($row), 2);
    };

    $short_text = function ($text, $length = 80) {
        $text = trim((string)$text);
        if ($text === '') {
            return '-';
        }

        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($text, 'UTF-8') > $length
                ? mb_substr($text, 0, $length, 'UTF-8') . '…'
                : $text;
        }

        return strlen($text) > $length
            ? substr($text, 0, $length) . '...'
            : $text;
    };

    /*
     * 検索条件
     */
    $filter_request_type = sanitize_text_field(wp_unslash($_GET['request_type'] ?? ''));
    $filter_model        = sanitize_text_field(wp_unslash($_GET['model'] ?? ''));
    $filter_from         = sanitize_text_field(wp_unslash($_GET['from_date'] ?? ''));
    $filter_to           = sanitize_text_field(wp_unslash($_GET['to_date'] ?? ''));
    $filter_conversation = sanitize_text_field(wp_unslash($_GET['conversation_key'] ?? ''));

    $where = ' WHERE 1=1 ';
    $params = [];

    if ($filter_request_type !== '') {
        $where .= ' AND request_type = %s ';
        $params[] = $filter_request_type;
    }

    if ($filter_model !== '') {
        $where .= ' AND model = %s ';
        $params[] = $filter_model;
    }

    if ($filter_from !== '') {
        $where .= ' AND created_at >= %s ';
        $params[] = $filter_from . ' 00:00:00';
    }

    if ($filter_to !== '') {
        $where .= ' AND created_at <= %s ';
        $params[] = $filter_to . ' 23:59:59';
    }

    if ($filter_conversation !== '') {
        $where .= ' AND conversation_key = %s ';
        $params[] = $filter_conversation;
    }

    $prepare_sql = function ($sql, $params = []) use ($wpdb) {
        if ($params) {
            return $wpdb->prepare($sql, ...$params);
        }
        return $sql;
    };

    /*
     * 基本集計
     */
    $daily_rows = $wpdb->get_results(
        "
        SELECT
            DATE(created_at) AS usage_date,
            COUNT(*) AS request_count,
            SUM(prompt_tokens) AS prompt_tokens,
            SUM(completion_tokens) AS completion_tokens,
            SUM(total_tokens) AS total_tokens
        FROM funup_fgo_ai_logs
        GROUP BY DATE(created_at)
        ORDER BY usage_date DESC
        LIMIT 31
        ",
        ARRAY_A
    );

    $summary = $wpdb->get_row(
        "
        SELECT
            COUNT(*) AS request_count,
            SUM(prompt_tokens) AS prompt_tokens,
            SUM(completion_tokens) AS completion_tokens,
            SUM(total_tokens) AS total_tokens
        FROM funup_fgo_ai_logs
        ",
        ARRAY_A
    );

    $monthly = $wpdb->get_row(
        "
        SELECT
            COUNT(*) AS request_count,
            SUM(prompt_tokens) AS prompt_tokens,
            SUM(completion_tokens) AS completion_tokens,
            SUM(total_tokens) AS total_tokens
        FROM funup_fgo_ai_logs
        WHERE created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
        ",
        ARRAY_A
    );

    $last_month = $wpdb->get_row(
        "
        SELECT
            COUNT(*) AS request_count,
            SUM(prompt_tokens) AS prompt_tokens,
            SUM(completion_tokens) AS completion_tokens,
            SUM(total_tokens) AS total_tokens
        FROM funup_fgo_ai_logs
        WHERE created_at >= DATE_FORMAT(CURDATE() - INTERVAL 1 MONTH, '%Y-%m-01')
          AND created_at <  DATE_FORMAT(CURDATE(), '%Y-%m-01')
        ",
        ARRAY_A
    );

    $today = $wpdb->get_row(
        "
        SELECT
            COUNT(*) AS request_count,
            SUM(prompt_tokens) AS prompt_tokens,
            SUM(completion_tokens) AS completion_tokens,
            SUM(total_tokens) AS total_tokens
        FROM funup_fgo_ai_logs
        WHERE DATE(created_at) = CURDATE()
        ",
        ARRAY_A
    );

    $adoption = $wpdb->get_row(
        "
        SELECT
            COUNT(*) AS total,
            SUM(ai_draft_text = reply_text) AS adopted,
            SUM(ai_draft_text <> reply_text) AS edited
        FROM funup_fgo_replies
        WHERE status = 'sent'
          AND ai_draft_text IS NOT NULL
        ",
        ARRAY_A
    );

    $quality = $wpdb->get_row(
        "
        SELECT
            COUNT(*) AS total,
            SUM(ai_similarity_percent >= 99.9) AS exact_adopted,
            SUM(ai_similarity_percent >= 80 AND ai_similarity_percent < 99.9) AS minor_edit,
            SUM(ai_similarity_percent >= 50 AND ai_similarity_percent < 80) AS major_edit,
            SUM(ai_similarity_percent < 50) AS reference_only,
            AVG(ai_similarity_percent) AS avg_similarity
        FROM funup_fgo_replies
        WHERE status = 'sent'
          AND ai_draft_text IS NOT NULL
          AND ai_similarity_percent IS NOT NULL
        ",
        ARRAY_A
    );

    $model_rows = $wpdb->get_results(
        "
        SELECT
            model,
            COUNT(*) AS request_count,
            SUM(prompt_tokens) AS prompt_tokens,
            SUM(completion_tokens) AS completion_tokens,
            SUM(total_tokens) AS total_tokens
        FROM funup_fgo_ai_logs
        GROUP BY model
        ORDER BY total_tokens DESC
        ",
        ARRAY_A
    );

    $group_rows = $wpdb->get_results(
    "
    SELECT
        CASE
            WHEN request_type = 'reply'
                THEN 'reply'
            ELSE 'polish'
        END AS group_type,
        COUNT(*) AS request_count,
        SUM(prompt_tokens) AS prompt_tokens,
        SUM(completion_tokens) AS completion_tokens,
        SUM(total_tokens) AS total_tokens
    FROM funup_fgo_ai_logs
    GROUP BY group_type
    ORDER BY request_count DESC
    ",
    ARRAY_A
    );


    $type_rows = $wpdb->get_results(
        "
        SELECT
            request_type,
            COUNT(*) AS request_count,
            SUM(prompt_tokens) AS prompt_tokens,
            SUM(completion_tokens) AS completion_tokens,
            SUM(total_tokens) AS total_tokens
        FROM funup_fgo_ai_logs
        GROUP BY request_type
        ORDER BY request_count DESC
        ",
        ARRAY_A
    );

    $type_labels = [
        'reply'           => 'AI返信案作成',
        'polish_standard' => 'AIで整える',
        'polish_shorter'  => 'もっと短く',
        'polish_softer'   => 'もっと柔らかく',
        'polish_polite'   => '少し丁寧に',
    ];

    $model_options = $wpdb->get_col(
        "
        SELECT DISTINCT model
        FROM funup_fgo_ai_logs
        WHERE model IS NOT NULL
          AND model <> ''
        ORDER BY model
        "
    );

    $recent_ai_logs_sql = "
        SELECT
            id,
            created_at,
            conversation_key,
            request_type,
            model,
            prompt_tokens,
            completion_tokens,
            total_tokens,
            response_text
        FROM funup_fgo_ai_logs
        {$where}
        ORDER BY created_at DESC, id DESC
        LIMIT 100
    ";
    $recent_ai_logs = $wpdb->get_results(
        $prepare_sql($recent_ai_logs_sql, $params),
        ARRAY_A
    );

    $quality_rows = $wpdb->get_results(
        "
        SELECT
            id,
            created_at,
            conversation_key,
            ai_similarity_percent,
            ai_draft_text,
            reply_text
        FROM funup_fgo_replies
        WHERE status = 'sent'
          AND ai_draft_text IS NOT NULL
          AND ai_similarity_percent IS NOT NULL
        ORDER BY ai_similarity_percent ASC, id DESC
        LIMIT 20
        ",
        ARRAY_A
    );

    $learning_rows = $wpdb->get_results(
        "
        SELECT
            id,
            created_at,
            conversation_key,
            ai_similarity_percent,
            ai_draft_text,
            reply_text
        FROM funup_fgo_replies
        WHERE status = 'sent'
          AND ai_draft_text IS NOT NULL
        ORDER BY id DESC
        LIMIT 20
        ",
        ARRAY_A
    );

    $total   = (int)($adoption['total'] ?? 0);
    $adopted = (int)($adoption['adopted'] ?? 0);
    $edited  = (int)($adoption['edited'] ?? 0);

    $adopted_rate = $total > 0 ? round(($adopted / $total) * 100, 1) : 0;
    $edited_rate  = $total > 0 ? round(($edited / $total) * 100, 1) : 0;

    $quality_total = (int)($quality['total'] ?? 0);
    $exact_adopted = (int)($quality['exact_adopted'] ?? 0);
    $minor_edit = (int)($quality['minor_edit'] ?? 0);
    $major_edit = (int)($quality['major_edit'] ?? 0);
    $reference_only = (int)($quality['reference_only'] ?? 0);
    $avg_similarity = $quality_total > 0
        ? round((float)$quality['avg_similarity'], 1)
        : 0;

    $summary_rows = [
        '本日' => $today,
        '今月' => $monthly,
        '先月' => $last_month,
        '累計' => $summary,
    ];

    echo '<div class="wrap">';
    echo '<h1>FGO AI利用状況</h1>';
    echo funup_fgo_legacy_migration_notice_html();

    echo '<h2>AI返信案の採用状況</h2>';
    echo '<table class="widefat striped" style="max-width:900px;">';
    echo '<thead><tr>';
    echo '<th>対象送信数</th>';
    echo '<th>AIそのまま採用</th>';
    echo '<th>AI修正送信</th>';
    echo '<th>採用率</th>';
    echo '<th>修正率</th>';
    echo '</tr></thead>';
    echo '<tbody><tr>';
    echo '<td>' . esc_html($total) . '</td>';
    echo '<td>' . esc_html($adopted) . '件</td>';
    echo '<td>' . esc_html($edited) . '件</td>';
    echo '<td>' . esc_html($adopted_rate) . '%</td>';
    echo '<td>' . esc_html($edited_rate) . '%</td>';
    echo '</tr></tbody>';
    echo '</table>';

    echo '<h2 style="margin-top:24px;">AI返信案の品質分類</h2>';
    echo '<table class="widefat striped" style="max-width:1000px;">';
    echo '<thead><tr>';
    echo '<th>対象送信数</th>';
    echo '<th>平均類似率</th>';
    echo '<th>完全採用</th>';
    echo '<th>軽微修正</th>';
    echo '<th>大幅修正</th>';
    echo '<th>参考利用</th>';
    echo '</tr></thead>';
    echo '<tbody><tr>';
    echo '<td>' . esc_html($quality_total) . '</td>';
    echo '<td>' . esc_html($avg_similarity) . '%</td>';
    echo '<td>' . esc_html($exact_adopted) . '件</td>';
    echo '<td>' . esc_html($minor_edit) . '件</td>';
    echo '<td>' . esc_html($major_edit) . '件</td>';
    echo '<td>' . esc_html($reference_only) . '件</td>';
    echo '</tr></tbody>';
    echo '</table>';

    echo '<h2 style="margin-top:24px;">トークン利用サマリー</h2>';
    echo '<table class="widefat striped" style="max-width:1100px;">';
    echo '<thead><tr>';
    echo '<th>期間</th>';
    echo '<th>回数</th>';
    echo '<th>平均tokens/回</th>';
    echo '<th>入力tokens</th>';
    echo '<th>出力tokens</th>';
    echo '<th>合計tokens</th>';
    echo '<th>概算費用</th>';
    echo '</tr></thead>';
    echo '<tbody>';

    foreach ($summary_rows as $label => $row) {
        $request_count = (int)($row['request_count'] ?? 0);
        $total_tokens = (int)($row['total_tokens'] ?? 0);
        $avg_tokens = $request_count > 0 ? round($total_tokens / $request_count) : 0;

        echo '<tr>';
        echo '<td>' . esc_html($label) . '</td>';
        echo '<td>' . esc_html($request_count) . '</td>';
        echo '<td>' . esc_html($avg_tokens) . '</td>';
        echo '<td>' . esc_html((int)($row['prompt_tokens'] ?? 0)) . '</td>';
        echo '<td>' . esc_html((int)($row['completion_tokens'] ?? 0)) . '</td>';
        echo '<td>' . esc_html($total_tokens) . '</td>';
        echo '<td>' . esc_html($format_cost($row)) . '</td>';
        echo '</tr>';
    }

    echo '</tbody>';
    echo '</table>';

    echo '<h2>AI利用（大分類）</h2>';

echo '<table class="widefat striped">';
echo '<thead>';
echo '<tr>';
echo '<th>分類</th>';
echo '<th>回数</th>';
echo '<th>トークン</th>';
echo '</tr>';
echo '</thead>';
echo '<tbody>';

foreach ($group_rows as $row) {

    $label =
        $row['group_type'] === 'reply'
            ? 'AI返信案作成'
            : 'AI整形';

    echo '<tr>';

    echo '<td>' . esc_html($label) . '</td>';

    echo '<td>'
        . number_format((int)$row['request_count'])
        . '</td>';

    echo '<td>'
        . number_format((int)$row['total_tokens'])
        . '</td>';

    echo '</tr>';
}

echo '</tbody>';
echo '</table>';


    echo '<h2 style="margin-top:24px;">機能別利用状況</h2>';
    echo '<table class="widefat striped" style="max-width:1100px;">';
    echo '<thead><tr>';
    echo '<th>機能</th>';
    echo '<th>回数</th>';
    echo '<th>平均tokens/回</th>';
    echo '<th>入力tokens</th>';
    echo '<th>出力tokens</th>';
    echo '<th>合計tokens</th>';
    echo '<th>概算費用</th>';
    echo '</tr></thead>';
    echo '<tbody>';

    foreach ($type_rows as $row) {
        $request_type = $row['request_type'] ?: 'reply';
        $type_label = $type_labels[$request_type] ?? $request_type;
        $request_count = (int)$row['request_count'];
        $total_tokens = (int)$row['total_tokens'];
        $avg_tokens = $request_count > 0 ? round($total_tokens / $request_count) : 0;

        echo '<tr>';
        echo '<td>' . esc_html($type_label) . '</td>';
        echo '<td>' . esc_html($request_count) . '</td>';
        echo '<td>' . esc_html($avg_tokens) . '</td>';
        echo '<td>' . esc_html((int)$row['prompt_tokens']) . '</td>';
        echo '<td>' . esc_html((int)$row['completion_tokens']) . '</td>';
        echo '<td>' . esc_html($total_tokens) . '</td>';
        echo '<td>' . esc_html($format_cost($row)) . '</td>';
        echo '</tr>';
    }

    if (!$type_rows) {
        echo '<tr><td colspan="7">機能別利用ログはまだありません。</td></tr>';
    }

    echo '</tbody>';
    echo '</table>';

    echo '<h2 style="margin-top:24px;">モデル別利用状況</h2>';
    echo '<table class="widefat striped" style="max-width:1100px;">';
    echo '<thead><tr>';
    echo '<th>モデル</th>';
    echo '<th>回数</th>';
    echo '<th>平均tokens/回</th>';
    echo '<th>入力tokens</th>';
    echo '<th>出力tokens</th>';
    echo '<th>合計tokens</th>';
    echo '<th>概算費用</th>';
    echo '</tr></thead>';
    echo '<tbody>';

    foreach ($model_rows as $row) {
        $request_count = (int)$row['request_count'];
        $total_tokens = (int)$row['total_tokens'];
        $avg_tokens = $request_count > 0 ? round($total_tokens / $request_count) : 0;

        echo '<tr>';
        echo '<td>' . esc_html($row['model'] ?: '-') . '</td>';
        echo '<td>' . esc_html($request_count) . '</td>';
        echo '<td>' . esc_html($avg_tokens) . '</td>';
        echo '<td>' . esc_html((int)$row['prompt_tokens']) . '</td>';
        echo '<td>' . esc_html((int)$row['completion_tokens']) . '</td>';
        echo '<td>' . esc_html($total_tokens) . '</td>';
        echo '<td>' . esc_html($format_cost($row)) . '</td>';
        echo '</tr>';
    }

    if (!$model_rows) {
        echo '<tr><td colspan="7">モデル別利用ログはまだありません。</td></tr>';
    }

    echo '</tbody>';
    echo '</table>';

    echo '<h2 style="margin-top:24px;">日別トークン利用量</h2>';
    echo '<table class="widefat striped" style="max-width:1100px;">';
    echo '<thead><tr>';
    echo '<th>日付</th>';
    echo '<th>回数</th>';
    echo '<th>平均tokens/回</th>';
    echo '<th>入力tokens</th>';
    echo '<th>出力tokens</th>';
    echo '<th>合計tokens</th>';
    echo '<th>概算費用</th>';
    echo '</tr></thead>';
    echo '<tbody>';

    foreach ($daily_rows as $row) {
        $request_count = (int)$row['request_count'];
        $total_tokens = (int)$row['total_tokens'];
        $avg_tokens = $request_count > 0 ? round($total_tokens / $request_count) : 0;

        echo '<tr>';
        echo '<td>' . esc_html($row['usage_date']) . '</td>';
        echo '<td>' . esc_html($request_count) . '</td>';
        echo '<td>' . esc_html($avg_tokens) . '</td>';
        echo '<td>' . esc_html((int)$row['prompt_tokens']) . '</td>';
        echo '<td>' . esc_html((int)$row['completion_tokens']) . '</td>';
        echo '<td>' . esc_html($total_tokens) . '</td>';
        echo '<td>' . esc_html($format_cost($row)) . '</td>';
        echo '</tr>';
    }

    if (!$daily_rows) {
        echo '<tr><td colspan="7">AI利用ログはまだありません。</td></tr>';
    }

    echo '</tbody>';
    echo '</table>';

    echo '<h2 style="margin-top:24px;">AIログ検索</h2>';
    echo '<form method="get" style="margin:12px 0 16px;padding:12px;background:#fff;border:1px solid #dcdcde;max-width:1100px;">';
    echo '<input type="hidden" name="page" value="funup-fgo-ai-usage">';

    echo '<label>機能 ';
    echo '<select name="request_type">';
    echo '<option value="">すべて</option>';
    foreach ($type_labels as $value => $label) {
        echo '<option value="' . esc_attr($value) . '" ' . selected($filter_request_type, $value, false) . '>';
        echo esc_html($label);
        echo '</option>';
    }
    echo '</select>';
    echo '</label> ';

    echo '<label>モデル ';
    echo '<select name="model">';
    echo '<option value="">すべて</option>';
    foreach ($model_options as $model) {
        echo '<option value="' . esc_attr($model) . '" ' . selected($filter_model, $model, false) . '>';
        echo esc_html($model);
        echo '</option>';
    }
    echo '</select>';
    echo '</label> ';

    echo '<label>開始日 ';
    echo '<input type="date" name="from_date" value="' . esc_attr($filter_from) . '">';
    echo '</label> ';

    echo '<label>終了日 ';
    echo '<input type="date" name="to_date" value="' . esc_attr($filter_to) . '">';
    echo '</label> ';

    echo '<label>conversation_key ';
    echo '<input type="text" name="conversation_key" value="' . esc_attr($filter_conversation) . '" style="width:260px;">';
    echo '</label> ';

    echo '<button type="submit" class="button button-primary">検索</button> ';
    echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=funup-fgo-ai-usage')) . '">クリア</a>';
    echo '</form>';

    echo '<table class="widefat striped" style="max-width:1200px;">';
    echo '<thead><tr>';
    echo '<th>日時</th>';
    echo '<th>機能</th>';
    echo '<th>モデル</th>';
    echo '<th>tokens</th>';
    echo '<th>会話</th>';
    echo '<th>AI出力</th>';
    echo '</tr></thead>';
    echo '<tbody>';

    foreach ($recent_ai_logs as $row) {
        $request_type = $row['request_type'] ?: 'reply';
        $type_label = $type_labels[$request_type] ?? $request_type;

        $detail_url = add_query_arg(
            [
                'page'             => 'funup-fgo-thread-detail',
                'conversation_key' => $row['conversation_key'],
            ],
            admin_url('admin.php')
        );

        echo '<tr>';
        echo '<td>' . esc_html(mysql2date('Y-m-d H:i', $row['created_at'])) . '</td>';
        echo '<td>' . esc_html($type_label) . '</td>';
        echo '<td>' . esc_html($row['model']) . '</td>';
        echo '<td>' . esc_html((int)$row['total_tokens']) . '</td>';
        echo '<td><a href="' . esc_url($detail_url) . '">会話詳細</a></td>';
        echo '<td style="max-width:420px;white-space:pre-wrap;">' . esc_html($short_text($row['response_text'], 120)) . '</td>';
        echo '</tr>';
    }

    if (!$recent_ai_logs) {
        echo '<tr><td colspan="6">条件に一致するAIログはありません。</td></tr>';
    }

    echo '</tbody>';
    echo '</table>';

    echo '<h2 style="margin-top:24px;">AI品質ランキング（大幅修正順）</h2>';
    echo '<p style="color:#666;">類似率が低い順に表示します。プロンプト改善の参考にします。</p>';
    echo '<table class="widefat striped" style="max-width:1200px;">';
    echo '<thead><tr>';
    echo '<th>日時</th>';
    echo '<th>類似率</th>';
    echo '<th>会話</th>';
    echo '<th>AI案</th>';
    echo '<th>送信文</th>';
    echo '</tr></thead>';
    echo '<tbody>';

    foreach ($quality_rows as $row) {
        $detail_url = add_query_arg(
            [
                'page'             => 'funup-fgo-thread-detail',
                'conversation_key' => $row['conversation_key'],
            ],
            admin_url('admin.php')
        );

        echo '<tr>';
        echo '<td>' . esc_html(mysql2date('Y-m-d H:i', $row['created_at'])) . '</td>';
        echo '<td>' . esc_html($row['ai_similarity_percent']) . '%</td>';
        echo '<td><a href="' . esc_url($detail_url) . '">会話詳細</a></td>';
        echo '<td style="max-width:360px;white-space:pre-wrap;">' . esc_html($short_text($row['ai_draft_text'], 120)) . '</td>';
        echo '<td style="max-width:360px;white-space:pre-wrap;">' . esc_html($short_text($row['reply_text'], 120)) . '</td>';
        echo '</tr>';
    }

    if (!$quality_rows) {
        echo '<tr><td colspan="5">品質ランキング対象の送信ログはまだありません。</td></tr>';
    }

    echo '</tbody>';
    echo '</table>';

    echo '<h2 style="margin-top:24px;">AI修正データ（直近20件）</h2>';
    echo '<p style="color:#666;">AI案と実際の送信文を並べて確認します。将来のプロンプト改善用データです。</p>';
    echo '<table class="widefat striped" style="max-width:1200px;">';
    echo '<thead><tr>';
    echo '<th>日時</th>';
    echo '<th>類似率</th>';
    echo '<th>会話</th>';
    echo '<th>AI案</th>';
    echo '<th>送信文</th>';
    echo '</tr></thead>';
    echo '<tbody>';

    foreach ($learning_rows as $row) {
        $detail_url = add_query_arg(
            [
                'page'             => 'funup-fgo-thread-detail',
                'conversation_key' => $row['conversation_key'],
            ],
            admin_url('admin.php')
        );

        $similarity = $row['ai_similarity_percent'] !== null
            ? $row['ai_similarity_percent'] . '%'
            : '-';

        echo '<tr>';
        echo '<td>' . esc_html(mysql2date('Y-m-d H:i', $row['created_at'])) . '</td>';
        echo '<td>' . esc_html($similarity) . '</td>';
        echo '<td><a href="' . esc_url($detail_url) . '">会話詳細</a></td>';
        echo '<td style="max-width:360px;white-space:pre-wrap;">' . esc_html($short_text($row['ai_draft_text'], 120)) . '</td>';
        echo '<td style="max-width:360px;white-space:pre-wrap;">' . esc_html($short_text($row['reply_text'], 120)) . '</td>';
        echo '</tr>';
    }

    if (!$learning_rows) {
        echo '<tr><td colspan="5">AI修正データはまだありません。</td></tr>';
    }

    echo '</tbody>';
    echo '</table>';

    echo '<p style="margin-top:12px;color:#666;">';
    echo '※概算費用は設定単価と為替レートにもとづく目安です。実際の請求額とは異なる場合があります。';
    echo '<br>';
    echo '※プロンプト本文は現在ログ保存していないため、この画面ではAI出力のみ確認できます。';
    echo '</p>';

    echo '</div>';
}

