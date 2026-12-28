<?php
/**
 * Tests for the stale-save guard: a save from a screen that was opened before someone else's save.
 * 古い画面からの保存を止める機能のテスト。ほかの人が保存する前に開いた画面からの保存を確かめる。
 *
 * Saves go through core's edit_post() and the REST server, so the hook wiring is covered too.
 * 保存はコアの edit_post() と REST サーバーを通すので、フックの配線も一緒に確かめている。
 *
 * @package etbs-edit-conflict-guard
 */

/**
 * Covers recording the last save, judging a screen against it, and the messages.
 * 最後の保存の記録、画面との照合、文言を確かめる。
 */
class Test_Etbs_Ecg_Stale_Save extends Etbs_Ecg_Test_Case {

	/**
	 * User A, who opens the screen first.
	 * 先に画面を開く A さん。
	 *
	 * @var int
	 */
	private $user_a;

	/**
	 * User B, who saves after that.
	 * その後に保存する B さん。
	 *
	 * @var int
	 */
	private $user_b;

	/**
	 * Creates both users and includes core's admin functions.
	 * 2人のユーザーを作り、コアの管理画面用関数を読み込む。
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$this->user_a = $this->factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Alice',
			)
		);
		$this->user_b = $this->factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Bob',
			)
		);
	}

	/**
	 * Creates a published post that has no recorded save yet.
	 * 保存の記録がまだ無い、公開済みの投稿を作る。
	 *
	 * @param array $args Overrides for the post.
	 * @return int Post ID.
	 */
	private function create_post( $args = array() ) {
		return $this->factory()->post->create(
			array_merge(
				array(
					'post_status'  => 'publish',
					'post_author'  => $this->user_a,
					'post_title'   => 'Original title',
					'post_content' => 'Original content',
					'post_excerpt' => 'Original excerpt',
				),
				$args
			)
		);
	}

	/**
	 * Switches the user and forgets what the previous simulated request did.
	 * ユーザーを切り替え、直前に再現したリクエストの控えを忘れさせる。
	 *
	 * @param int $user_id User who sends the request.
	 * @return void
	 */
	private function start_request( $user_id ) {
		wp_set_current_user( $user_id );
		edlk_saved_in_request( 0, true );
	}

	/**
	 * Fills the overwrite part of a mark, as the "Overwrite and save" button does.
	 * 「上書きして保存」ボタンと同じく、印の上書き欄に最後の保存のトークンを入れる。
	 *
	 * @param string $mark    Mark.
	 * @param int    $post_id Post ID.
	 * @return string Mark with the permission.
	 */
	private function allow_overwrite( $mark, $post_id ) {
		return $mark . Etbs_Ecg_Save_Mark::get_token( $post_id );
	}

	/**
	 * Opens the classic edit screen and returns what it prints for this plugin.
	 * クラシックの編集画面を開き、このプラグイン用に出力された値を返す。
	 *
	 * @param int    $post_id   Post ID.
	 * @param int    $user_id   User who opens the screen.
	 * @param string $screen_id Screen ID the script would generate ('' = JavaScript is off).
	 * @return string The posted field value, or '' when the plugin printed none.
	 */
	private function open_screen( $post_id, $user_id, $screen_id ) {
		wp_set_current_user( $user_id );
		$this->enter_admin_context();
		$_GET['post'] = $post_id;
		do_action( 'load-post.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core's hook.
		ob_start();
		// Core passes the post already escaped for the edit form.
		// コアは、編集フォーム用にエスケープ済みの投稿を渡す.
		do_action( 'edit_form_top', get_post( $post_id, OBJECT, 'edit' ) );
		$html = ob_get_clean();
		unset( $_GET['post'] );
		if ( ! preg_match( '/name="edlk_mark" value="(\d+)\.\.([^"]+)"/', $html, $m ) ) {
			return '';
		}
		return $m[1] . '.' . $screen_id . '.' . $m[2];
	}

	/**
	 * Saves the post through edit_post(), as a classic save or as the block editor's meta box save.
	 * edit_post() で投稿を保存する。クラシックの保存、またはブロックエディタのメタボックス保存。
	 *
	 * @param int    $post_id  Post ID.
	 * @param int    $user_id  User who saves.
	 * @param string $mark     Mark field value ('' = not sent).
	 * @param array  $fields   Post fields to change.
	 * @param bool   $meta_box Whether this is the meta box save.
	 * @return string|null The error screen when the save was stopped, or null when it went through.
	 */
	private function classic_save( $post_id, $user_id, $mark, $fields = array(), $meta_box = false ) {
		$this->start_request( $user_id );
		$this->enter_admin_context();
		unset( $_POST['edlk_mark'], $_GET['meta-box-loader'] );
		if ( '' !== $mark ) {
			$_POST['edlk_mark'] = $mark;
		}
		if ( $meta_box ) {
			$_GET['meta-box-loader'] = '1';
		}
		$message                = null;
		$this->last_gate_status = null;
		try {
			edit_post(
				array_merge(
					array(
						'post_ID'   => $post_id,
						'post_type' => get_post_type( $post_id ),
					),
					$fields
				)
			);
		} catch ( WPDieException $e ) {
			$this->last_gate_status = $e->getCode();
			$message                = $e->getMessage();
		}
		unset( $_POST['edlk_mark'], $_GET['meta-box-loader'] );
		return $message;
	}

	/**
	 * Saves the post through the REST API, as the block editor does.
	 * ブロックエディタと同じく REST API で投稿を保存する。
	 *
	 * @param int    $post_id Post ID.
	 * @param int    $user_id User who saves.
	 * @param string $mark    X-Edlk-Mark header value ('' = not sent).
	 * @param array  $params  Fields to change.
	 * @param string $suffix  Appended to the route ('/autosaves' for an autosave).
	 * @return WP_REST_Response Response.
	 */
	private function rest_save( $post_id, $user_id, $mark, $params, $suffix = '' ) {
		$this->start_request( $user_id );
		unset( $_SERVER['HTTP_X_EDLK_MARK'] );
		if ( '' !== $mark ) {
			$_SERVER['HTTP_X_EDLK_MARK'] = $mark;
		}
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id . $suffix );
		$request->set_body_params( $params );
		$response = rest_get_server()->dispatch( $request );
		unset( $_SERVER['HTTP_X_EDLK_MARK'] );
		return $response;
	}

	/**
	 * Reproduces issue #25: A opens, B saves and closes, then A saves the old screen.
	 * issue #25 の再現。A が開き、B が保存して閉じ、そのあと A が古い画面から保存する。
	 *
	 * @return void
	 */
	public function test_old_classic_screen_does_not_overwrite() {
		$post_id = $this->create_post();
		$mark_a  = $this->open_screen( $post_id, $this->user_a, 'screen-a' );
		$mark_b  = $this->open_screen( $post_id, $this->user_b, 'screen-b' );
		$this->assertNull( $this->classic_save( $post_id, $this->user_b, $mark_b, array( 'post_content' => 'Written by Bob' ) ) );

		$this->classic_save( $post_id, $this->user_a, $mark_a, array( 'post_content' => 'Written by Alice' ) );

		$this->assertSame( 'Written by Bob', get_post( $post_id )->post_content, 'B の保存が A の古い画面に上書きされた' );
	}

	/**
	 * Reproduces issue #25 through the REST API (the block editor).
	 * issue #25 を REST API（ブロックエディタ）で再現する。
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_old_block_screen_does_not_overwrite() {
		$post_id = $this->create_post();
		$mark_a  = $this->open_screen( $post_id, $this->user_a, 'screen-a' );
		$mark_b  = $this->open_screen( $post_id, $this->user_b, 'screen-b' );
		define( 'REST_REQUEST', true );
		$this->assertSame( 200, $this->rest_save( $post_id, $this->user_b, $mark_b, array( 'content' => 'Written by Bob' ) )->get_status() );

		$this->rest_save( $post_id, $this->user_a, $mark_a, array( 'content' => 'Written by Alice' ) );

		$this->assertSame( 'Written by Bob', get_post( $post_id )->post_content, 'B の保存が A の古い画面に上書きされた' );
	}

	/**
	 * Tests that a screen's own saves never stop it, with an autosave by the draft's author in between.
	 * 自分の保存では止まらないことを確かめる。下書きの作成者本人の自動保存を挟んでも同じ。
	 *
	 * @return void
	 */
	public function test_own_saves_are_not_stopped() {
		$post_id = $this->create_post( array( 'post_status' => 'draft' ) );
		$mark    = $this->open_screen( $post_id, $this->user_a, 'screen-a' );
		$this->assertNull( $this->classic_save( $post_id, $this->user_a, $mark, array( 'post_content' => 'First' ) ) );
		$this->assertNull( $this->classic_save( $post_id, $this->user_a, $mark, array( 'post_content' => 'Second' ) ) );

		// The author's autosave writes to the draft itself, through Heartbeat.
		// 作成者の自動保存は、Heartbeat を通って下書き本体に書き込む.
		$this->start_request( $this->user_a );
		add_filter( 'wp_doing_ajax', '__return_true' );
		$_POST['data'] = array( 'edlk' => array( 'mark' => $mark ) );
		$before        = Etbs_Ecg_Save_Mark::get_token( $post_id );
		$autosave      = function () use ( $post_id ) {
			edit_post(
				array(
					'post_ID'      => $post_id,
					'post_type'    => 'post',
					'post_content' => 'Autosaved',
				)
			);
		};
		remove_all_actions( 'wp_ajax_heartbeat' );
		add_action( 'wp_ajax_heartbeat', $autosave );
		do_action( 'wp_ajax_heartbeat' );
		unset( $_POST['data'] );
		remove_all_filters( 'wp_doing_ajax' );
		$this->assertNotSame( $before, Etbs_Ecg_Save_Mark::get_token( $post_id ), '本体に書く自動保存は記録される' );

		$this->assertNull( $this->classic_save( $post_id, $this->user_a, $mark, array( 'post_content' => 'Third' ) ) );
		$this->assertSame( 'Third', get_post( $post_id )->post_content );
	}

	/**
	 * Tests that another screen of the same account is stopped too, and named as such.
	 * 同じアカウントの別の画面も止まり、そのように書かれることを確かめる。
	 *
	 * @return void
	 */
	public function test_same_account_in_another_screen() {
		$post_id = $this->create_post();
		$old     = $this->open_screen( $post_id, $this->user_a, 'screen-1' );
		$new     = $this->open_screen( $post_id, $this->user_a, 'screen-2' );
		$this->assertNull( $this->classic_save( $post_id, $this->user_a, $new, array( 'post_content' => 'Newer' ) ) );

		$message = $this->classic_save( $post_id, $this->user_a, $old, array( 'post_content' => 'Older' ) );
		$this->assertStringContainsString( 'Another screen under the same account saved this post', $message );
		$this->assertStringNotContainsString( 'Alice', $message );
	}

	/**
	 * Tests that a permission to overwrite works for one save only, and is void once someone saves again.
	 * 上書きの許可が1回の保存に限られ、また誰かが保存したら無効になることを確かめる。
	 *
	 * @return void
	 */
	public function test_overwrite_permission() {
		$post_id = $this->create_post();
		$mark    = $this->open_screen( $post_id, $this->user_a, 'screen-a' );
		$this->classic_save( $post_id, $this->user_b, '', array( 'post_content' => 'Bob 1' ) );
		$allowed = $this->allow_overwrite( $mark, $post_id );

		// Bob saves again before Alice uses the permission.
		// Alice が許可を使う前に、Bob がもう一度保存する.
		$this->classic_save( $post_id, $this->user_b, '', array( 'post_content' => 'Bob 2' ) );
		$this->assertNotNull( $this->classic_save( $post_id, $this->user_a, $allowed, array( 'post_content' => 'Alice' ) ) );
		$this->assertSame( 'Bob 2', get_post( $post_id )->post_content );

		$allowed = $this->allow_overwrite( $mark, $post_id );
		$this->assertNull( $this->classic_save( $post_id, $this->user_a, $allowed, array( 'post_content' => 'Alice' ) ) );
		$this->assertSame( 'Alice', get_post( $post_id )->post_content );

		// The same permission does not cover the next save by Bob.
		// 同じ許可は、Bob の次の保存には効かない.
		$this->classic_save( $post_id, $this->user_b, '', array( 'post_content' => 'Bob 3' ) );
		$this->assertNotNull( $this->classic_save( $post_id, $this->user_a, $allowed, array( 'post_content' => 'Alice 2' ) ) );
	}

	/**
	 * Tests the saves that must go through although the post was saved elsewhere.
	 * ほかで保存されていても通すべき保存を確かめる。
	 *
	 * @return void
	 */
	public function test_saves_that_are_let_through() {
		$post_id  = $this->create_post();
		$other_id = $this->create_post();
		$mark     = $this->open_screen( $post_id, $this->user_a, 'screen-a' );
		$foreign  = $this->open_screen( $other_id, $this->user_a, 'screen-a' );
		$cases    = array(
			'no mark (opened before the update, Quick Edit)' => '',
			'mark of another post' => $foreign,
			'malformed mark'       => $post_id . '.x.y',
		);
		foreach ( $cases as $name => $value ) {
			$this->classic_save( $post_id, $this->user_b, '', array( 'post_content' => 'Bob' ) );
			$this->assertNull( $this->classic_save( $post_id, $this->user_a, $value, array( 'post_content' => $name ) ), $name );
			$this->assertSame( $name, get_post( $post_id )->post_content, $name );
		}

		// The setting is off: nothing is stopped, but saves are still recorded.
		// 設定が切なら止めない。ただし記録は続ける.
		update_option( 'edlk_guard_stale', '0' );
		$before = Etbs_Ecg_Save_Mark::get_token( $post_id );
		$this->classic_save( $post_id, $this->user_b, '', array( 'post_content' => 'Bob' ) );
		$this->assertNotSame( $before, Etbs_Ecg_Save_Mark::get_token( $post_id ) );
		$this->assertNull( $this->classic_save( $post_id, $this->user_a, $mark, array( 'post_content' => 'Guard is off' ) ) );

		// Turning it on works at once for a screen that is already open.
		// 入にすれば、すでに開いている画面にもすぐ効く.
		update_option( 'edlk_guard_stale', '1' );
		$this->classic_save( $post_id, $this->user_b, '', array( 'post_content' => 'Bob' ) );
		$this->assertNotNull( $this->classic_save( $post_id, $this->user_a, $mark, array( 'post_content' => 'Alice' ) ) );
	}

	/**
	 * Tests that the meta box save is never stopped alone, and counts as a save by its screen.
	 * メタボックス保存だけが止まることは無く、その画面の保存として記録されることを確かめる。
	 *
	 * @return void
	 */
	public function test_meta_box_save_is_never_stopped_alone() {
		$post_id = $this->create_post();
		$mark    = $this->open_screen( $post_id, $this->user_a, 'screen-a' );
		$this->assertNull( $this->classic_save( $post_id, $this->user_a, $mark, array( 'post_content' => 'Post' ) ) );

		// Bob saves between the two halves of Alice's save.
		// Alice の保存の前半と後半の間に、Bob が保存する.
		$this->classic_save( $post_id, $this->user_b, '', array( 'post_content' => 'Bob' ) );
		$this->assertNull( $this->classic_save( $post_id, $this->user_a, $mark, array(), true ), 'メタボックスだけが止まった' );

		$last = Etbs_Ecg_Save_Mark::get_last_save( $post_id );
		$this->assertSame( 'screen-a', $last['screen'] );
		$this->assertSame( $this->user_a, $last['user_id'] );
	}

	/**
	 * Tests that a plugin updating the post again from save_post is not stopped halfway.
	 * プラグインが save_post の中で投稿をもう一度更新しても、途中で止まらないことを確かめる。
	 *
	 * @return void
	 */
	public function test_second_update_in_one_request() {
		$post_id = $this->create_post();
		// JavaScript is off, so the mark has no screen ID to recognise its own save by.
		// JavaScript が切なので、自分の保存を見分ける画面 ID が印に無い.
		$mark   = $this->open_screen( $post_id, $this->user_a, '' );
		$update = function ( $id ) use ( &$update ) {
			remove_action( 'save_post', $update, 20 );
			wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => 'Second update',
				)
			);
		};
		add_action( 'save_post', $update, 20 );
		$this->assertNull( $this->classic_save( $post_id, $this->user_a, $mark, array( 'post_content' => 'Alice' ) ) );
		$this->assertSame( 'Second update', get_post( $post_id )->post_title );
	}

	/**
	 * Tests the error screen of a stopped classic save: status, wording, and the input kept as an autosave.
	 * クラシックの保存を止めたときのエラー画面を確かめる。ステータス、文言、自動保存として残した入力。
	 *
	 * @return void
	 */
	public function test_stopped_classic_save_keeps_input() {
		$post_id = $this->create_post( array( 'post_title' => 'Tom & Jerry' ) );
		$mark    = $this->open_screen( $post_id, $this->user_a, '' );
		$this->classic_save( $post_id, $this->user_b, '', array( 'post_content' => 'Bob' ) );

		$message = $this->classic_save(
			$post_id,
			$this->user_a,
			$mark,
			array(
				'post_title'   => 'Alice title',
				'post_content' => 'Back\\\\slash "quoted"',
				'post_excerpt' => 'Alice excerpt',
			)
		);
		$this->assertSame( 409, $this->last_gate_status );
		$this->assertStringContainsString( 'Bob saved this post at', $message );
		$this->assertStringContainsString( 'Changed: Content<', $message, '加工済みのタイトルを「変わった」と誤らない' );
		$this->assertStringContainsString( 'kept as an autosave', $message );

		$autosave = wp_get_post_autosave( $post_id, $this->user_a );
		$this->assertNotFalse( $autosave );
		$this->assertSame( 'Alice title', $autosave->post_title );
		$this->assertSame( 'Back\\slash "quoted"', $autosave->post_content );
		$this->assertSame( 'Alice excerpt', $autosave->post_excerpt );
		$this->assertSame( 'Bob', get_post( $post_id )->post_content );
	}

	/**
	 * Tests that keeping the input as an autosave writes nothing else of the stopped save into the post.
	 * Another plugin's save_post handler also runs for that autosave, with the form still submitted.
	 * 入力を自動保存に残すとき、止めた保存のほかの値が投稿本体に書き込まれないことを確かめる。
	 * ほかのプラグインの save_post の処理は、フォームが送信されたまま、この自動保存でも動く。
	 *
	 * @return void
	 */
	public function test_edlk_keep_as_autosave() {
		$read       = function ( $source ) {
			return isset( $source['box'] ) ? sanitize_text_field( wp_unslash( $source['box'] ) ) : '';
		};
		$test_cases = array(
			array(
				'test_condition_name' => 'DOING_AUTOSAVE だけを確認する処理',
				'handler'             => function ( $id ) use ( $read ) {
					if ( ! ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) && isset( $_POST['box'] ) ) {
						update_post_meta( $id, 'box', $read( $_POST ) );
					}
				},
			),
			array(
				'test_condition_name' => 'nonce を確認する処理',
				'handler'             => function ( $id ) use ( $read ) {
					if ( isset( $_POST['box_nonce'] ) && wp_verify_nonce( sanitize_key( $_POST['box_nonce'] ), 'box' ) ) {
						update_post_meta( $id, 'box', $read( $_POST ) );
					}
				},
			),
			array(
				'test_condition_name' => '$_REQUEST から読む処理',
				'handler'             => function ( $id ) use ( $read ) {
					if ( isset( $_REQUEST['box'] ) ) {
						update_post_meta( $id, 'box', $read( $_REQUEST ) );
					}
				},
			),
			array(
				'test_condition_name' => '$_FILES から読む処理',
				'handler'             => function ( $id ) use ( $read ) {
					if ( isset( $_FILES['box'] ) ) {
						update_post_meta( $id, 'box', $read( array( 'box' => $_FILES['box']['name'] ) ) );
					}
				},
			),
			array(
				'test_condition_name' => '値が無いと空で保存する処理',
				'handler'             => function ( $id ) use ( $read ) {
					update_post_meta( $id, 'box', $read( $_POST ) );
				},
			),
			array(
				'test_condition_name' => 'メタを消してから足し直す処理',
				'handler'             => function ( $id ) use ( $read ) {
					$parent = wp_is_post_revision( $id );
					delete_post_meta( $id, 'box' );
					add_post_meta( $parent ? $parent : $id, 'box', $read( $_POST ) );
				},
			),
			array(
				'test_condition_name' => '投稿メタ以外の場所にも保存する処理',
				'handler'             => function ( $id ) use ( $read ) {
					update_post_meta( $id, 'box', $read( $_POST ) );
					// Reads all three, so leaving any one of them visible is noticed.
					// 3つとも読むので、どれか1つでも隠し忘れると気づける.
					foreach ( array( $_POST, $_REQUEST, isset( $_FILES['box'] ) ? array( 'box' => $_FILES['box']['name'] ) : array() ) as $source ) {
						if ( isset( $source['box'] ) ) {
							update_option( 'edlk_test_box', $read( $source ) );
						}
					}
				},
			),
			array(
				'test_condition_name' => '投稿本体のタイトルも書き換える処理',
				'handler'             => function ( $id ) use ( $read ) {
					static $running = false;
					if ( $running ) {
						return;
					}
					$running = true;
					$parent  = wp_is_post_revision( $id );
					update_post_meta( $id, 'box', $read( $_POST ) );
					try {
						wp_update_post(
							array(
								'ID'         => $parent ? $parent : $id,
								'post_title' => 'Title ' . $read( $_POST ),
							)
						);
					} finally {
						$running = false;
					}
				},
			),
		);
		$original   = array( $_POST, $_REQUEST, $_FILES );

		foreach ( $test_cases as $test_case ) {
			foreach ( array( 'edit_post', 'post_preview' ) as $save ) {
				$case    = $test_case['test_condition_name'] . '（' . $save . '）';
				$post_id = $this->create_post( array( 'post_status' => 'draft' ) );
				$mark_a  = $this->open_screen( $post_id, $this->user_a, 'screen-a' );
				$mark_b  = $this->open_screen( $post_id, $this->user_b, 'screen-b' );
				add_action( 'save_post', $test_case['handler'] );

				// B saves first. This also shows that the handler really writes.
				// B が先に保存する。処理が本当に書き込むことの確認も兼ねる.
				$this->submit_form( $post_id, $this->user_b, $mark_b, 'Bob' );
				edit_post();
				$this->assertSame( array( 'Bob' ), get_post_meta( $post_id, 'box' ), $case );
				$title  = get_post( $post_id )->post_title;
				$option = get_option( 'edlk_test_box' );

				// B closes the screen, then A saves or previews from the old one.
				// B が画面を閉じた後、A が古い画面から保存またはプレビューする.
				delete_post_meta( $post_id, '_edit_lock' );
				$this->submit_form( $post_id, $this->user_a, $mark_a, 'Alice' );
				$form   = array( $_POST['box'], $_REQUEST['box'], $_FILES['box'] );
				$status = null;
				try {
					$save();
				} catch ( WPDieException $e ) {
					$status = $e->getCode();
				}
				remove_action( 'save_post', $test_case['handler'] );

				$this->assertSame( 409, $status, $case );
				$this->assertSame( array( 'Bob' ), get_post_meta( $post_id, 'box' ), $case . ': 止めた保存が投稿本体のメタを変えた' );
				$this->assertSame( $option, get_option( 'edlk_test_box' ), $case . ': 止めた保存の値が投稿メタ以外の場所に入った' );
				$this->assertSame( $title, get_post( $post_id )->post_title, $case );
				$this->assertSame( 'Bob content', get_post( $post_id )->post_content, $case );

				// The input is kept, and everything put aside is back.
				// 入力は残り、退避したものはすべて戻っている.
				$autosave = wp_get_post_autosave( $post_id, $this->user_a );
				$this->assertNotFalse( $autosave, $case );
				$this->assertSame( 'Alice content', $autosave->post_content, $case );
				$this->assertSame( $form, array( $_POST['box'], $_REQUEST['box'], $_FILES['box'] ), $case );
				$this->assertNotFalse( update_post_meta( $post_id, 'box', 'Later' ), $case . ': 止めた後もメタを書けない' );

				list( $_POST, $_REQUEST, $_FILES ) = $original;
			}
		}
	}

	/**
	 * Fills the superglobals the way a submitted classic edit form does.
	 * クラシックの編集フォームを送信したときと同じように、スーパーグローバルを埋める。
	 *
	 * @param int    $post_id Post ID.
	 * @param int    $user_id User who submits the form.
	 * @param string $mark    Mark field value.
	 * @param string $value   Value of the other plugin's field, and the start of the content.
	 * @return void
	 */
	private function submit_form( $post_id, $user_id, $mark, $value ) {
		$this->start_request( $user_id );
		$this->enter_admin_context();
		$_POST    = array(
			'post_ID'              => $post_id,
			'post_type'            => 'post',
			'post_author_override' => $this->user_a,
			'post_title'           => 'Original title',
			'content'              => $value . ' content',
			'edlk_mark'            => $mark,
			'box'                  => $value,
			'box_nonce'            => wp_create_nonce( 'box' ),
		);
		$_REQUEST = $_POST;
		$_FILES   = array( 'box' => array( 'name' => $value ) );
	}

	/**
	 * Tests the REST error, that a REST autosave is not stopped, and that overwriting works.
	 * REST のエラーの中身、自動保存が止まらないこと、上書きできることを確かめる。
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_rest_responses() {
		$post_id = $this->create_post();
		$mark    = $this->open_screen( $post_id, $this->user_a, 'screen-a' );
		define( 'REST_REQUEST', true );
		$this->rest_save( $post_id, $this->user_b, '', array( 'title' => 'Bob' ) );

		$response = $this->rest_save( $post_id, $this->user_a, $mark, array( 'title' => 'Alice' ) );
		$data     = $response->get_data();
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'edlk_stale', $data['code'] );
		$this->assertSame( 'Changed: Title', $data['data']['stale']['changed'] );
		$this->assertSame( get_permalink( $post_id ), $data['data']['stale']['viewUrl'] );
		$this->assertSame( Etbs_Ecg_Save_Mark::get_token( $post_id ), $data['data']['stale']['token'] );

		$this->assertSame( 200, $this->rest_save( $post_id, $this->user_a, $mark, array( 'content' => 'Autosave' ), '/autosaves' )->get_status() );
		$this->assertSame( 'Bob', get_post( $post_id )->post_title );

		$allowed = $this->allow_overwrite( $mark, $post_id );
		$this->assertSame( 200, $this->rest_save( $post_id, $this->user_a, $allowed, array( 'title' => 'Alice' ) )->get_status() );
		$this->assertSame( 'Alice', get_post( $post_id )->post_title );
		$this->assertSame( 200, $this->rest_save( $post_id, $this->user_a, $mark, array( 'title' => 'Alice 2' ) )->get_status(), '続けて保存しても止まらない' );
	}

	/**
	 * Tests that a save made while the screen is still loading is noticed.
	 * 画面の読み込み中に入った保存にも気づくことを確かめる。
	 *
	 * @return void
	 */
	public function test_save_while_screen_is_loading() {
		$post_id = $this->create_post();
		Etbs_Ecg_Save_Mark::record( $post_id, 'screen-c', $this->user_b );
		$_GET['post'] = $post_id;
		do_action( 'load-post.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core's hook.
		unset( $_GET['post'] );
		$before = Etbs_Ecg_Save_Mark::get_token( $post_id );
		Etbs_Ecg_Save_Mark::record( $post_id, 'screen-b', $this->user_b );
		$this->assertSame( $before, edlk_get_opening_token( $post_id ) );
	}

	/**
	 * Tests which requests are recorded as a save.
	 * どのリクエストを保存として記録するかを確かめる。
	 *
	 * @return void
	 */
	public function test_edlk_should_record_save() {
		$this->start_request( $this->user_a );
		$this->enter_admin_context();
		$pages = array(
			'post.php'       => true,
			'edit.php'       => true,
			'revision.php'   => true,
			'admin-post.php' => false,
		);
		foreach ( $pages as $page => $expected ) {
			$GLOBALS['pagenow'] = $page;
			$this->assertSame( $expected, edlk_should_record_save(), $page );
		}

		$GLOBALS['pagenow'] = 'post.php';
		add_filter( 'wp_doing_cron', '__return_true' );
		$this->assertFalse( edlk_should_record_save(), 'cron' );
		remove_all_filters( 'wp_doing_cron' );

		add_filter( 'wp_doing_ajax', '__return_true' );
		$result = null;
		$probe  = function () use ( &$result ) {
			$result = edlk_should_record_save();
		};
		foreach (
			array(
				'inline-save' => true,
				'heartbeat'   => true,
				'add-meta'    => false,
			) as $action => $expected
		) {
			remove_all_actions( 'wp_ajax_' . $action );
			add_action( 'wp_ajax_' . $action, $probe );
			do_action( 'wp_ajax_' . $action ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core's hook.
			$this->assertSame( $expected, $result, $action );
		}
		remove_all_filters( 'wp_doing_ajax' );

		$this->start_request( 0 );
		$this->assertFalse( edlk_should_record_save(), 'ログインしていない' );
		$this->start_request( $this->user_a );
		set_current_screen( 'front' );
		$this->assertFalse( edlk_should_record_save(), 'フロント' );
	}

	/**
	 * Tests parsing a mark.
	 * 印の読み解きを確かめる。
	 *
	 * @return void
	 */
	public function test_parse() {
		$hashes = implode( '-', array_fill( 0, 4, '0123456789ab' ) );
		$this->assertSame(
			array(
				'post_id'   => 12,
				'screen'    => 'scr',
				'base'      => 'none',
				'hashes'    => $hashes,
				'overwrite' => '',
			),
			Etbs_Ecg_Save_Mark::parse( "12.scr.none.$hashes." )
		);
		foreach ( array( null, array(), '', "12.scr..$hashes.", "12.scr.none.$hashes", "12.scr.none.$hashes.\n", '12.scr.none.abc.', "x.scr.none.$hashes." ) as $bad ) {
			$this->assertNull( Etbs_Ecg_Save_Mark::parse( $bad ) );
		}
	}

	/**
	 * Tests the names of the changed items.
	 * 変わった項目の書き方を確かめる。
	 *
	 * @return void
	 */
	public function test_changed_items() {
		$cases = array(
			'Changed: Title, Content'                     => array(
				'post_title'   => 'T',
				'post_content' => 'C',
			),
			'Changed: Excerpt'                            => array( 'post_excerpt' => 'E' ),
			'Changed: Status'                             => array( 'post_status' => 'draft' ),
			'Changed: Other items, such as custom fields' => array(),
		);
		foreach ( $cases as $expected => $fields ) {
			$post_id = $this->create_post();
			$mark    = Etbs_Ecg_Save_Mark::parse( $this->open_screen( $post_id, $this->user_a, 'screen-a' ) );
			$this->classic_save( $post_id, $this->user_b, '', $fields );
			$this->start_request( $this->user_a );
			$stale = edlk_check_stale( $post_id, $mark );
			$this->assertSame( $expected, $stale['changed'] );
		}
	}

	/**
	 * Tests that Heartbeat and the lock check tell a screen its status.
	 * Heartbeat とロック確認が、画面に印の状態を知らせることを確かめる。
	 *
	 * @return void
	 */
	public function test_status_is_sent_to_the_screen() {
		$post_id = $this->create_post();
		$mark_a  = $this->open_screen( $post_id, $this->user_a, 'screen-a' );
		$mark_b  = $this->open_screen( $post_id, $this->user_b, 'screen-b' );
		$this->classic_save( $post_id, $this->user_b, $mark_b, array( 'post_content' => 'Bob' ) );
		$token = Etbs_Ecg_Save_Mark::get_token( $post_id );

		$this->start_request( $this->user_b );
		$own = apply_filters( 'heartbeat_received', array(), array( 'edlk' => array( 'mark' => $mark_b ) ), 'post' );
		$this->assertSame( $token, $own['edlk']['base'] );
		$this->assertArrayNotHasKey( 'stale', $own['edlk'] );

		$this->start_request( $this->user_a );
		$old = apply_filters( 'heartbeat_received', array(), array( 'edlk' => array( 'mark' => $mark_a ) ), 'post' );
		$this->assertSame( $token, $old['edlk']['stale']['token'] );

		// Someone who cannot edit the post learns nothing.
		// 投稿を編集できない人には何も知らせない.
		$this->start_request( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( array(), apply_filters( 'heartbeat_received', array(), array( 'edlk' => array( 'mark' => $mark_a ) ), 'post' ) );

		// The lock check carries the same data.
		// ロック確認の応答にも同じデータが入る.
		$this->start_request( $this->user_a );
		$_REQUEST['nonce']   = wp_create_nonce( 'edlk_nonce' );
		$_POST['post_id']    = $post_id;
		$_POST['session_id'] = 'session-a';
		$_POST['edlk_mark']  = $mark_a;
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ), 1 );
		ob_start();
		try {
			edlk_ajax_acquire();
		} catch ( WPDieException $e ) {
			unset( $e );
		}
		$response = json_decode( ob_get_clean(), true );
		unset( $_REQUEST['nonce'], $_POST['post_id'], $_POST['session_id'] );
		$this->assertFalse( $response['data']['locked'] );
		$this->assertSame( $token, $response['data']['stale']['token'] );
	}

	/**
	 * Tests that the setting can be turned off although it was never saved before.
	 * 一度も保存していない状態から、設定を切れることを確かめる。
	 *
	 * @return void
	 */
	public function test_setting_can_be_turned_off() {
		$this->assertTrue( edlk_is_stale_guard_enabled(), '初期値は入' );
		$this->start_request( $this->user_a );
		$stop = function () {
			throw new RuntimeException( 'redirect' );
		};
		add_filter( 'wp_redirect', $stop );
		foreach ( array( false, true ) as $enabled ) {
			$_REQUEST['_wpnonce'] = wp_create_nonce( 'edlk_save_settings' );
			unset( $_POST['edlk_guard_stale'] );
			if ( $enabled ) {
				$_POST['edlk_guard_stale'] = '1';
			}
			try {
				Etbs_Ecg_Settings_Page::handle_save_settings();
			} catch ( RuntimeException $e ) {
				unset( $e );
			}
			$this->assertSame( $enabled, edlk_is_stale_guard_enabled() );
		}
		remove_filter( 'wp_redirect', $stop );
		unset( $_REQUEST['_wpnonce'], $_POST['edlk_guard_stale'] );
	}

	/**
	 * Tests that uninstalling deletes the marks and keeps the setting.
	 * アンインストールで印が消え、設定は残ることを確かめる。
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @return void
	 */
	public function test_uninstall_deletes_marks() {
		$post_id = $this->create_post();
		Etbs_Ecg_Save_Mark::record( $post_id, 'screen-a', $this->user_a );
		update_option( 'edlk_guard_stale', '0' );
		define( 'WP_UNINSTALL_PLUGIN', 'etbs-edit-conflict-guard/etbs-edit-conflict-guard.php' );
		require dirname( __DIR__ ) . '/uninstall.php';
		$this->assertNull( Etbs_Ecg_Save_Mark::get_last_save( $post_id ) );
		$this->assertSame( '0', get_option( 'edlk_guard_stale' ) );
	}
}
