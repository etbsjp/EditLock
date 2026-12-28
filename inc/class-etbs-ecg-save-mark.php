<?php
/**
 * Remembers which edit screen saved a post last, and judges whether another screen is out of date.
 * どの編集画面が最後に投稿を保存したかを記録し、別の画面が古くなっていないかを判定する。
 *
 * @package etbs-edit-conflict-guard
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Two marks are compared.
 * 2つの印を比べる。
 *
 * - The last-save mark: private post meta, rewritten on every save (token, screen, user, time).
 * - The screen mark: a string each edit screen sends with its requests, in the form
 *   "post ID.screen ID.base token.hashes.overwrite token". The base token is the last-save token at the
 *   time the screen was opened.
 * - 最後の保存の印: 投稿の非公開メタ。保存のたびに書き換える（トークン・画面・ユーザー・時刻）。
 * - 画面の印: 各編集画面がリクエストに付けて送る文字列。形は
 *   「投稿 ID.画面 ID.基準トークン.ハッシュ.上書きトークン」。基準トークンは、画面を開いた時点の
 *   最後の保存のトークン。
 */
class Etbs_Ecg_Save_Mark {

	/**
	 * Post meta key of the last-save mark (uninstall.php deletes it).
	 * 最後の保存の印のメタキー（uninstall.php が消す）。
	 */
	const META_KEY = '_edlk_last_save';

	/**
	 * Token that stands for "no save has been recorded yet".
	 * 「保存の記録がまだ無い」を表すトークン。
	 */
	const NO_SAVE = 'none';

	/**
	 * Post fields that are named when they differ, in display order.
	 * 違っていたときに名前を挙げる投稿の項目（表示順）。
	 */
	const FIELDS = array( 'post_title', 'post_content', 'post_excerpt', 'post_status' );

	/**
	 * Gets the last-save mark of a post.
	 * 投稿の最後の保存の印を返す。
	 *
	 * @param int $post_id Post ID.
	 * @return array|null Array with token, screen, user_id and time (Unix time), or null when there is none.
	 */
	public static function get_last_save( $post_id ) {
		$last = get_post_meta( $post_id, self::META_KEY, true );
		if ( ! is_array( $last ) || empty( $last['token'] ) ) {
			return null;
		}
		return array_merge(
			array(
				'screen'  => '',
				'user_id' => 0,
				'time'    => 0,
			),
			$last
		);
	}

	/**
	 * Gets the token of the last save, or NO_SAVE.
	 * 最後の保存のトークンを返す。記録が無ければ NO_SAVE。
	 *
	 * @param int $post_id Post ID.
	 * @return string Token.
	 */
	public static function get_token( $post_id ) {
		$last = self::get_last_save( $post_id );
		return $last ? $last['token'] : self::NO_SAVE;
	}

	/**
	 * Records a save, with a new token every time.
	 * 保存を記録する。トークンは毎回新しくする。
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $screen_id Screen that saved, or '' when it did not say.
	 * @param int    $user_id   User who saved.
	 * @return void
	 */
	public static function record( $post_id, $screen_id, $user_id ) {
		update_post_meta(
			$post_id,
			self::META_KEY,
			array(
				'token'   => wp_generate_uuid4(),
				'screen'  => $screen_id,
				'user_id' => $user_id,
				'time'    => time(),
			)
		);
	}

	/**
	 * Builds short hashes of the fields in FIELDS, joined with "-".
	 * FIELDS の各項目の短いハッシュを「-」でつないで返す。
	 *
	 * The post is read again by ID: wp-admin/post.php holds a copy already escaped for the edit form,
	 * whose title would not match the saved one when it contains "&", for example.
	 * 投稿は ID で読み直す。wp-admin/post.php が持つのは編集フォーム用にエスケープ済みの写しで、
	 * タイトルに「&」などがあると保存済みの値と一致しないため。
	 *
	 * @param int $post_id Post ID.
	 * @return string Hashes.
	 */
	public static function hash_fields( $post_id ) {
		$post   = get_post( $post_id );
		$hashes = array();
		foreach ( self::FIELDS as $field ) {
			$hashes[] = substr( md5( $post ? (string) $post->$field : '' ), 0, 12 );
		}
		return implode( '-', $hashes );
	}

	/**
	 * Parses a screen mark sent by a client.
	 * クライアントから届いた画面の印を読み解く。
	 *
	 * @param mixed $value Raw value (already unslashed).
	 * @return array|null Array with post_id, screen, base, hashes and overwrite, or null when malformed.
	 */
	public static function parse( $value ) {
		$pattern = '/^(\d{1,20})\.([A-Za-z0-9_-]{0,64})\.([A-Za-z0-9-]{1,64})\.([0-9a-f]{12}(?:-[0-9a-f]{12}){3})\.([A-Za-z0-9-]{0,64})\z/';
		if ( ! is_string( $value ) || 1 !== preg_match( $pattern, $value, $matches ) ) {
			return null;
		}
		return array(
			'post_id'   => (int) $matches[1],
			'screen'    => $matches[2],
			'base'      => $matches[3],
			'hashes'    => $matches[4],
			'overwrite' => $matches[5],
		);
	}

	/**
	 * Tells whether the last save was made by the screen the mark belongs to.
	 * 最後に保存したのが、この印の画面自身かどうかを返す。
	 *
	 * @param array      $mark Parsed screen mark.
	 * @param array|null $last Last-save mark.
	 * @return bool True when the screen saved last.
	 */
	public static function is_own_save( $mark, $last ) {
		return $last && '' !== $mark['screen'] && $last['screen'] === $mark['screen'];
	}

	/**
	 * Tells whether the post was saved elsewhere after the screen was opened.
	 * 画面を開いた後に、投稿がほかの場所で保存されたかどうかを返す。
	 *
	 * @param array      $mark Parsed screen mark.
	 * @param array|null $last Last-save mark.
	 * @return bool True when the screen is out of date.
	 */
	public static function is_stale( $mark, $last ) {
		if ( ! $last || $last['token'] === $mark['base'] || self::is_own_save( $mark, $last ) ) {
			return false;
		}
		// The permission to overwrite names one save, so any later save makes it void.
		// 上書きの許可は特定の1回の保存に対するものなので、その後に保存があれば無効になる.
		return $last['token'] !== $mark['overwrite'];
	}

	/**
	 * Lists the fields that differ between the screen's starting point and the saved post.
	 * 画面を開いた時点と、保存済みの投稿とで違っている項目を返す。
	 *
	 * @param array $mark Parsed screen mark.
	 * @return string[] Names from FIELDS.
	 */
	public static function get_changed_fields( $mark ) {
		$before = explode( '-', $mark['hashes'] );
		$after  = explode( '-', self::hash_fields( $mark['post_id'] ) );
		return array_values( array_intersect_key( self::FIELDS, array_diff_assoc( $after, $before ) ) );
	}
}
