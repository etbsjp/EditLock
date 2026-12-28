<?php
/**
 * Stops a save from an edit screen that was opened before someone else's save, and says so.
 * ほかの人が保存する前に開いた編集画面からの保存を止め、そのことを知らせる。
 *
 * @package etbs-edit-conflict-guard
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( ! function_exists( 'edlk_is_stale_guard_enabled' ) ) {
	/**
	 * Checks whether saves from an out-of-date edit screen are stopped (on by default).
	 * 古くなった編集画面からの保存を止める設定かどうかを返す（初期値は入）。
	 *
	 * @return bool True when the guard is on.
	 */
	function edlk_is_stale_guard_enabled() {
		return '0' !== (string) get_option( 'edlk_guard_stale', '1' );
	}
}

if ( ! function_exists( 'edlk_get_request_mark' ) ) {
	/**
	 * Gets the screen mark sent with the current request, when it belongs to the given post.
	 * 現在のリクエストに付いてきた画面の印を、指定の投稿のものであれば返す。
	 *
	 * The post ID has to match: the block editor also saves other posts (synced patterns) from the
	 * same screen, and other plugins may update another post during a save.
	 * 投稿 ID の一致が要る。ブロックエディタは同じ画面から別の投稿（同期パターン）も保存し、ほかの
	 * プラグインが保存の途中で別の投稿を更新することもあるため。
	 *
	 * @param int $post_id Post ID.
	 * @return array|null Parsed screen mark, or null when none was sent for this post.
	 */
	function edlk_get_request_mark( $post_id ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Core or the caller verifies the nonce; this value grants nothing by itself.
		$raw = '';
		if ( isset( $_POST['edlk_mark'] ) && is_string( $_POST['edlk_mark'] ) ) {
			// Classic editor form, and this plugin's own Ajax.
			// クラシックエディタのフォームと、このプラグイン自身の Ajax.
			$raw = sanitize_text_field( wp_unslash( $_POST['edlk_mark'] ) );
		} elseif ( isset( $_SERVER['HTTP_X_EDLK_MARK'] ) ) {
			// Block editor (REST and the meta box save).
			// ブロックエディタ（REST とメタボックス保存）.
			$raw = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_EDLK_MARK'] ) );
		} elseif ( isset( $_POST['data']['edlk']['mark'] ) && is_string( $_POST['data']['edlk']['mark'] ) ) {
			// Heartbeat, which also carries the classic editor's autosave.
			// Heartbeat。クラシックエディタの自動保存もこれで届く.
			$raw = sanitize_text_field( wp_unslash( $_POST['data']['edlk']['mark'] ) );
		}
		// phpcs:enable

		$mark = Etbs_Ecg_Save_Mark::parse( $raw );
		return $mark && (int) $post_id === $mark['post_id'] ? $mark : null;
	}
}

if ( ! function_exists( 'edlk_saved_in_request' ) ) {
	/**
	 * Tells whether this request has already saved the post, or notes that it has.
	 * このリクエストがすでにその投稿を保存したかどうかを返す。または、保存したことを控える。
	 *
	 * A plugin may update the same post again from save_post. That second update belongs to a save that
	 * was let through, so it must not be stopped halfway.
	 * プラグインが save_post の中で同じ投稿をもう一度更新することがある。それは通した保存の続きなので、
	 * 途中で止めてはいけない。
	 *
	 * @param int  $post_id Post ID (0 with $set clears the notes).
	 * @param bool $set     Whether to note the save.
	 * @return bool True when the post was saved in this request.
	 */
	function edlk_saved_in_request( $post_id, $set = false ) {
		static $saved = array();
		if ( $set ) {
			$saved = $post_id ? array_merge( $saved, array( (int) $post_id ) ) : array();
		}
		return in_array( (int) $post_id, $saved, true );
	}
}

if ( ! function_exists( 'edlk_should_record_save' ) ) {
	/**
	 * Tells whether the current request is one whose save is recorded.
	 * 現在のリクエストが、保存を記録する対象かどうかを返す。
	 *
	 * Recorded: the classic and block editors, the meta box save, Quick Edit, Bulk Edit, restoring a
	 * revision, and an autosave that writes to the post itself. Other Ajax requests are left out because
	 * they may come from the open edit screen itself (core's "Add Custom Field", for one) without a mark,
	 * and would make that screen look out of date.
	 * 記録するもの: クラシックとブロックの両エディタ、メタボックス保存、クイック編集、一括編集、
	 * リビジョンの復元、投稿本体に書き込む自動保存。それ以外の Ajax は外す。開いている編集画面自身が
	 * 印を付けずに送ることがあり（コアの「カスタムフィールドを追加」など）、その画面が古いと
	 * 誤判定してしまうため。
	 *
	 * @return bool True when the save is recorded.
	 */
	function edlk_should_record_save() {
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ! is_user_logged_in() ) {
			return false;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}
		if ( ! is_admin() ) {
			return false;
		}
		if ( wp_doing_ajax() ) {
			return doing_action( 'wp_ajax_inline-save' ) || doing_action( 'wp_ajax_heartbeat' );
		}
		return isset( $GLOBALS['pagenow'] ) && in_array( $GLOBALS['pagenow'], array( 'post.php', 'edit.php', 'revision.php' ), true );
	}
}

if ( ! function_exists( 'edlk_record_save' ) ) {
	/**
	 * Records who saved the post last. Runs even while the guard is off, so that turning it on works at once.
	 * 最後に保存した人を記録する。設定が切の間も続ける（入にした直後から働くようにするため）。
	 *
	 * @param int     $post_id ID of the saved post.
	 * @param WP_Post $post    Saved post.
	 * @return void
	 */
	function edlk_record_save( $post_id, $post ) {
		// Revisions are left out here as well: their post type has no admin UI.
		// リビジョンもここで外れる（管理画面を持たない投稿タイプのため）.
		if ( 'auto-draft' === $post->post_status || ! edlk_is_post_type_enabled( $post->post_type ) || ! edlk_should_record_save() ) {
			return;
		}
		$mark = edlk_get_request_mark( $post_id );
		Etbs_Ecg_Save_Mark::record( $post_id, $mark ? $mark['screen'] : '', get_current_user_id() );
		edlk_saved_in_request( $post_id, true );
	}
	add_action( 'save_post', 'edlk_record_save', 10, 2 );
}

if ( ! function_exists( 'edlk_get_opening_token' ) ) {
	/**
	 * Gets the last-save token as it was when this edit screen started loading.
	 * この編集画面が読み込みを始めた時点の、最後の保存のトークンを返す。
	 *
	 * It is read before core reads the post. Read later, a save in between would leave the screen
	 * with old content and a new token, and the difference would never be noticed.
	 * コアが投稿を読むより前に読む。後で読むと、その間に保存があったとき、中身は古いのに
	 * トークンだけ新しい画面になり、違いに気づけない。
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $refresh Whether to read it again.
	 * @return string Token.
	 */
	function edlk_get_opening_token( $post_id, $refresh = false ) {
		static $tokens = array();
		if ( $refresh || ! isset( $tokens[ $post_id ] ) ) {
			$tokens[ $post_id ] = Etbs_Ecg_Save_Mark::get_token( $post_id );
		}
		return $tokens[ $post_id ];
	}
}

if ( ! function_exists( 'edlk_remember_opening_token' ) ) {
	/**
	 * Reads the token at the start of wp-admin/post.php.
	 * wp-admin/post.php の冒頭でトークンを読んでおく。
	 *
	 * @return void
	 */
	function edlk_remember_opening_token() {
		$post_id = isset( $_GET['post'] ) && is_scalar( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only reads which post is being opened.
		if ( $post_id ) {
			edlk_get_opening_token( $post_id, true );
		}
	}
	add_action( 'load-post.php', 'edlk_remember_opening_token' );
}

if ( ! function_exists( 'edlk_render_mark_field' ) ) {
	/**
	 * Prints the screen mark into the classic edit form, so the check also works without JavaScript.
	 * クラシックの編集フォームに画面の印を出力する（JavaScript が動かないときも確認できるように）。
	 *
	 * The screen ID is left empty here. The script fills it in, because a page restored from the
	 * browser's cache or a duplicated tab would otherwise share one ID.
	 * 画面 ID はここでは空にし、スクリプトが入れる。サーバーで作ると、ブラウザのキャッシュから戻った
	 * 画面や複製したタブが同じ ID になってしまうため。
	 *
	 * @param WP_Post $post Post being edited.
	 * @return void
	 */
	function edlk_render_mark_field( $post ) {
		if ( ! edlk_is_post_type_enabled( $post->post_type ) ) {
			return;
		}
		printf(
			'<input type="hidden" name="edlk_mark" value="%s" autocomplete="off">',
			esc_attr( $post->ID . '..' . edlk_get_opening_token( $post->ID ) . '.' . Etbs_Ecg_Save_Mark::hash_fields( $post->ID ) . '.' )
		);
	}
	add_action( 'edit_form_top', 'edlk_render_mark_field' );
}

if ( ! function_exists( 'edlk_get_rest_base' ) ) {
	/**
	 * Gets the REST base of a post type, so the script can recognise the save of the post itself.
	 * 投稿タイプの REST のベース名を返す。投稿本体の保存をスクリプトが見分けるために使う。
	 *
	 * @param string $post_type Post type slug.
	 * @return string REST base.
	 */
	function edlk_get_rest_base( $post_type ) {
		$object = get_post_type_object( $post_type );
		return $object && ! empty( $object->rest_base ) ? $object->rest_base : $post_type;
	}
}

if ( ! function_exists( 'edlk_get_latest_url' ) ) {
	/**
	 * Gets the URL where the saved content can be read: the public page or its preview, or the edit
	 * screen when the post type has no public page.
	 * 保存済みの内容を読める URL を返す。公開ページかそのプレビュー、公開ページが無い投稿タイプなら編集画面。
	 *
	 * @param WP_Post $post Post.
	 * @return string URL (not escaped).
	 */
	function edlk_get_latest_url( $post ) {
		if ( is_post_type_viewable( $post->post_type ) && 'trash' !== $post->post_status ) {
			$url = in_array( $post->post_status, array( 'publish', 'private' ), true ) ? get_permalink( $post ) : get_preview_post_link( $post );
			if ( $url ) {
				return $url;
			}
		}
		return (string) get_edit_post_link( $post->ID, 'raw' );
	}
}

if ( ! function_exists( 'edlk_format_save_time' ) ) {
	/**
	 * Formats the time of a save in the site's time zone, with the date when it was not today.
	 * 保存時刻をサイトのタイムゾーンで整形する。今日でなければ日付も付ける。
	 *
	 * @param int $time Unix time.
	 * @return string Formatted time.
	 */
	function edlk_format_save_time( $time ) {
		$local = get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $time ) );
		$today = substr( current_time( 'mysql' ), 0, 10 );
		if ( substr( $local, 0, 10 ) === $today ) {
			return mysql2date( get_option( 'time_format' ), $local );
		}
		return mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $local );
	}
}

if ( ! function_exists( 'edlk_get_stale_payload' ) ) {
	/**
	 * Builds everything the messages need: who saved, when, what changed, and where to read it.
	 * 文言に必要なもの一式を組み立てる。誰が・いつ・何を変えたか、どこで読めるか。
	 *
	 * @param WP_Post $post Post as it is saved now.
	 * @param array   $mark Parsed screen mark.
	 * @param array   $last Last-save mark.
	 * @return array Array with token, message, changed, warning and viewUrl (plain text, not escaped).
	 */
	function edlk_get_stale_payload( $post, $mark, $last ) {
		$saver = edlk_describe_holder( $last );
		$time  = edlk_format_save_time( (int) $last['time'] );

		// Who saved it, and whose changes are at risk.
		// 誰が保存したか、誰の変更が消えうるか.
		if ( $saver['is_self'] ) {
			/* translators: %s: time of the save */
			$message = sprintf( __( 'Another screen under the same account saved this post at %s, after you opened this screen.', 'etbs-edit-conflict-guard' ), $time );
			$warning = __( 'If you overwrite it, the changes made in that other screen may be lost.', 'etbs-edit-conflict-guard' );
		} elseif ( '' === $saver['name'] ) {
			/* translators: %s: time of the save */
			$message = sprintf( __( 'Another user saved this post at %s, after you opened this screen.', 'etbs-edit-conflict-guard' ), $time );
			$warning = __( 'If you overwrite it, that user\'s changes may be lost.', 'etbs-edit-conflict-guard' );
		} else {
			/* translators: 1: name of the user who saved the post, 2: time of the save */
			$message = sprintf( __( '%1$s saved this post at %2$s, after you opened this screen.', 'etbs-edit-conflict-guard' ), $saver['name'], $time );
			/* translators: %s: name of the user who saved the post */
			$warning = sprintf( __( 'If you overwrite it, the changes made by %s may be lost.', 'etbs-edit-conflict-guard' ), $saver['name'] );
		}

		// What changed since the screen was opened.
		// 画面を開いてから変わった項目.
		$labels  = array(
			'post_title'   => _x( 'Title', 'changed item', 'etbs-edit-conflict-guard' ),
			'post_content' => _x( 'Content', 'changed item', 'etbs-edit-conflict-guard' ),
			'post_excerpt' => _x( 'Excerpt', 'changed item', 'etbs-edit-conflict-guard' ),
			'post_status'  => _x( 'Status', 'changed item', 'etbs-edit-conflict-guard' ),
		);
		$changed = array();
		foreach ( Etbs_Ecg_Save_Mark::get_changed_fields( $mark ) as $field ) {
			$changed[] = $labels[ $field ];
		}
		$changed = $changed
			? implode( _x( ', ', 'separator between changed items', 'etbs-edit-conflict-guard' ), $changed )
			: __( 'Other items, such as custom fields', 'etbs-edit-conflict-guard' );

		return array(
			'token'   => $last['token'],
			'message' => $message,
			/* translators: %s: list of the items that changed, e.g. "Title, Content" */
			'changed' => sprintf( __( 'Changed: %s', 'etbs-edit-conflict-guard' ), $changed ),
			'warning' => $warning,
			'viewUrl' => edlk_get_latest_url( $post ),
		);
	}
}

if ( ! function_exists( 'edlk_check_stale' ) ) {
	/**
	 * Judges a screen, and returns the message data when its save must be stopped.
	 * 画面を判定し、保存を止めるべきなら文言用のデータを返す。
	 *
	 * @param int        $post_id Post ID.
	 * @param array|null $mark    Parsed screen mark, or null when none was sent (such a save is let through).
	 * @return array|null Data from edlk_get_stale_payload(), or null when the save may go on.
	 */
	function edlk_check_stale( $post_id, $mark ) {
		if ( ! $mark || ! edlk_is_stale_guard_enabled() || edlk_saved_in_request( $post_id ) ) {
			return null;
		}
		$post = get_post( $post_id );
		if ( ! $post || ! edlk_is_post_type_enabled( $post->post_type ) ) {
			return null;
		}
		$last = Etbs_Ecg_Save_Mark::get_last_save( $post_id );
		return Etbs_Ecg_Save_Mark::is_stale( $mark, $last ) ? edlk_get_stale_payload( $post, $mark, $last ) : null;
	}
}

if ( ! function_exists( 'edlk_get_mark_status' ) ) {
	/**
	 * Builds what a screen is told about its mark, for the lock check and Heartbeat.
	 * ロック確認と Heartbeat で、画面に印の状態を知らせるデータを組み立てる。
	 *
	 * @param int        $post_id Post ID.
	 * @param array|null $mark    Parsed screen mark.
	 * @return array 'base' and 'hashes' when the screen itself saved last (its new starting point),
	 *               'stale' when it is out of date, or an empty array.
	 */
	function edlk_get_mark_status( $post_id, $mark ) {
		if ( ! $mark ) {
			return array();
		}
		$last = Etbs_Ecg_Save_Mark::get_last_save( $post_id );
		if ( Etbs_Ecg_Save_Mark::is_own_save( $mark, $last ) ) {
			return array(
				'base'   => $last['token'],
				'hashes' => Etbs_Ecg_Save_Mark::hash_fields( $post_id ),
			);
		}
		$stale = edlk_check_stale( $post_id, $mark );
		return $stale ? array( 'stale' => $stale ) : array();
	}
}

if ( ! function_exists( 'edlk_heartbeat_mark_status' ) ) {
	/**
	 * Adds the mark status to the Heartbeat response, so a screen learns before saving that it is out of date.
	 * Heartbeat の応答に印の状態を足す。画面が古くなったことを、保存する前に知らせるため。
	 *
	 * @param array $response Heartbeat response data.
	 * @param array $data     Heartbeat request data.
	 * @return array Response data.
	 */
	function edlk_heartbeat_mark_status( $response, $data ) {
		$mark = Etbs_Ecg_Save_Mark::parse( isset( $data['edlk']['mark'] ) ? $data['edlk']['mark'] : null );
		if ( ! $mark || ! current_user_can( 'edit_post', $mark['post_id'] ) ) {
			return $response;
		}
		$status = edlk_get_mark_status( $mark['post_id'], $mark );
		if ( $status ) {
			$response['edlk'] = array_merge( isset( $response['edlk'] ) ? $response['edlk'] : array(), $status );
		}
		return $response;
	}
	add_filter( 'heartbeat_received', 'edlk_heartbeat_mark_status', 11, 2 );
}

if ( ! function_exists( 'edlk_keep_as_autosave' ) ) {
	/**
	 * Keeps the title, content and excerpt of a save that is about to be stopped, as an autosave.
	 * これから止める保存のタイトル・本文・抜粋を、自動保存として残す。
	 *
	 * Nothing else of the stopped save may be written. Creating the autosave fires save_post while the
	 * submitted form and its nonce are still valid, and update_post_meta() turns a revision ID into its
	 * parent's, so another plugin's meta box handler would write the old screen's values into the post.
	 * 止めた保存のほかの値は書き込ませない。自動保存を作ると、送信されたフォームと nonce が有効なまま
	 * save_post が発火する。update_post_meta() はリビジョンの ID を親投稿の ID に読み替えるので、
	 * ほかのプラグインのメタボックス保存が、古い画面の値を投稿本体に書いてしまう。
	 *
	 * @param WP_Post $post Post as it is saved now.
	 * @param array   $data Unslashed post data that was about to be saved.
	 * @return bool True when the input was kept.
	 */
	function edlk_keep_as_autosave( $post, $data ) {
		if ( ! function_exists( 'wp_create_post_autosave' ) ) {
			return false;
		}

		// A plugin updating the post from save_post is stopped too and comes back here. The input is already
		// kept by then; keeping that second update would replace it.
		// save_post の中で投稿本体を更新するプラグインも止まり、もう一度ここに来る。入力はすでに残って
		// いるので、2回目の内容で置き換えない.
		static $is_keeping = false;
		if ( $is_keeping ) {
			return true;
		}

		$input = array(
			'post_ID'     => $post->ID,
			'post_type'   => $post->post_type,
			'post_author' => $post->post_author,
		);
		foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) {
			$input[ $field ] = isset( $data[ $field ] ) ? $data[ $field ] : $post->$field;
		}

		// Hide the submitted form. Only the two fields this plugin's own gates read stay, so that a plugin
		// updating the post itself from save_post is still stopped.
		// 送信されたフォームを隠す。残すのは自分のゲートが読む2つの欄だけ。save_post の中で投稿本体を
		// 更新するプラグインがあっても、引き続き止めるため.
		// phpcs:disable WordPress.Security.NonceVerification -- Core has verified the nonce; the values are only put aside.
		$submitted = array( $_POST, $_REQUEST, $_FILES );
		$_POST     = array_intersect_key( $_POST, array_flip( array( 'edlk_mark', 'edlk_session_id' ) ) );
		$_REQUEST  = array();
		$_FILES    = array();
		// phpcs:enable

		// With the form hidden, a handler that does not check for its field would save an empty value.
		// So refuse every write to the post's own meta as well.
		// フォームを隠すと、欄の有無を確かめない処理は空の値を保存する。投稿本体のメタへの書き込みも断る.
		$refuse_meta = function ( $check, $object_id ) use ( $post ) {
			return (int) $object_id === (int) $post->ID ? false : $check;
		};
		$meta_hooks  = array( 'add_post_metadata', 'update_post_metadata', 'delete_post_metadata' );
		foreach ( $meta_hooks as $hook ) {
			add_filter( $hook, $refuse_meta, PHP_INT_MAX, 2 );
		}

		$is_keeping = true;
		try {
			$autosave_id = wp_create_post_autosave( wp_slash( $input ) );
		} finally {
			$is_keeping = false;
			foreach ( $meta_hooks as $hook ) {
				remove_filter( $hook, $refuse_meta, PHP_INT_MAX );
			}
			list( $_POST, $_REQUEST, $_FILES ) = $submitted;
		}
		return $autosave_id && ! is_wp_error( $autosave_id );
	}
}

if ( ! function_exists( 'edlk_stale_pre_post_update_gate' ) ) {
	/**
	 * Stops a classic editor save from an out-of-date screen. Runs after the lock gate (priority 1).
	 * 古くなった画面からのクラシックエディタの保存を止める。ロックのゲート（優先度 1）の後に動く。
	 *
	 * @param int   $post_id ID of the post being updated.
	 * @param array $data    Unslashed post data about to be saved.
	 * @return void
	 */
	function edlk_stale_pre_post_update_gate( $post_id, $data ) {
		// REST has its own gate, and autosaves are never stopped.
		// REST には専用のゲートがあり、自動保存は止めない.
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || edlk_is_autosave_request() ) {
			return;
		}
		// The meta box save follows a post save that was already let through. Stopping only this half
		// would lose the meta boxes silently, so it is never judged here.
		// メタボックス保存は、すでに通った本体の保存の続き。こちらだけ止めるとメタボックスの入力が
		// 黙って失われるので、ここでは判定しない.
		if ( edlk_is_meta_box_loader_request() ) {
			return;
		}
		if ( ! is_admin() || wp_doing_ajax() || ! is_user_logged_in() ) {
			return;
		}

		$stale = edlk_check_stale( $post_id, edlk_get_request_mark( $post_id ) );
		if ( ! $stale ) {
			return;
		}

		// Keep the input first, then show why the save was stopped.
		// 先に入力を残し、それから止めた理由を示す.
		$kept    = edlk_keep_as_autosave( get_post( $post_id ), $data );
		$message = '<p>' . esc_html( $stale['message'] ) . '<br>' . esc_html( $stale['changed'] ) . '</p>';
		if ( $kept ) {
			$message .= '<p>' . esc_html__( 'The title, content and excerpt you entered were kept as an autosave. Open the edit screen again to restore them.', 'etbs-edit-conflict-guard' ) . '</p>';
		} else {
			$message .= '<p>' . esc_html__( 'Use your browser\'s Back button to return to the edit screen and copy what you entered.', 'etbs-edit-conflict-guard' ) . '</p>';
		}
		$message .= '<p><a href="' . esc_url( $stale['viewUrl'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'View the latest in a new tab', 'etbs-edit-conflict-guard' ) . '</a></p>';
		$message .= '<p><a href="' . esc_url( (string) get_edit_post_link( $post_id, 'raw' ) ) . '">' . esc_html__( 'Open the edit screen again', 'etbs-edit-conflict-guard' ) . '</a></p>';

		wp_die(
			$message, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every part is escaped above.
			esc_html__( 'Save Blocked', 'etbs-edit-conflict-guard' ),
			array(
				'response'  => 409,
				'back_link' => true,
			)
		);
	}
	add_action( 'pre_post_update', 'edlk_stale_pre_post_update_gate', 2, 2 );
}

if ( ! function_exists( 'edlk_register_stale_rest_gates' ) ) {
	/**
	 * Registers the REST gate for every guarded post type.
	 * 対象の投稿タイプすべてに REST のゲートを登録する。
	 *
	 * @return void
	 */
	function edlk_register_stale_rest_gates() {
		foreach ( array_keys( edlk_get_editable_post_types() ) as $post_type ) {
			if ( edlk_is_post_type_enabled( $post_type ) ) {
				add_filter( "rest_pre_insert_{$post_type}", 'edlk_rest_stale_gate', 11, 2 );
			}
		}
	}
	add_action( 'rest_api_init', 'edlk_register_stale_rest_gates' );
}

if ( ! function_exists( 'edlk_rest_stale_gate' ) ) {
	/**
	 * Stops a REST save from an out-of-date screen. Runs after the lock gate (priority 10).
	 * 古くなった画面からの REST の保存を止める。ロックのゲート（優先度 10）の後に動く。
	 *
	 * @param stdClass|WP_Error $prepared_post Post data prepared for the save, or an earlier gate's error.
	 * @param WP_REST_Request   $request       Current REST request.
	 * @return stdClass|WP_Error The same value, or a WP_Error when the save is stopped.
	 */
	function edlk_rest_stale_gate( $prepared_post, $request ) {
		if ( is_wp_error( $prepared_post ) || empty( $prepared_post->ID ) || edlk_is_autosave_request( $request ) ) {
			return $prepared_post;
		}
		$stale = edlk_check_stale( $prepared_post->ID, edlk_get_request_mark( $prepared_post->ID ) );
		if ( ! $stale ) {
			return $prepared_post;
		}
		return new WP_Error(
			'edlk_stale',
			$stale['message'] . ' ' . __( 'What you have entered is still on this screen.', 'etbs-edit-conflict-guard' ),
			array(
				'status' => 409,
				'stale'  => $stale,
			)
		);
	}
}
