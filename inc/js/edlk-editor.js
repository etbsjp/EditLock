( function( $ ) {
	'use strict';

	if ( typeof EdlkData === 'undefined' ) { return; }

	var i18n         = EdlkData.i18n;
	var postId       = EdlkData.postId;
	var storageKey   = 'edlk_session_' + postId;
	var sessionId    = sessionStorage.getItem( storageKey );
	if ( ! sessionId ) {
		sessionId = createId();
		sessionStorage.setItem( storageKey, sessionId );
	}

	/*
	 * The mark this screen sends with every save, so the server can tell whether the post was saved
	 * elsewhere after this screen was opened. The screen ID is new on every load and is not kept in
	 * sessionStorage, because a duplicated tab copies sessionStorage.
	 * この画面が保存のたびに送る印。画面を開いた後にほかで保存されたかを、サーバーがこれで見分ける。
	 * 画面 ID は読み込みのたびに作り、sessionStorage には置かない（タブを複製すると中身も写るため）。
	 */
	var screenMark = { screen: createId(), base: EdlkData.markBase, hashes: EdlkData.markHashes, overwrite: '' };

	// The save this screen has already been told about, so Heartbeat does not repeat the notice.
	// すでに知らせた保存。Heartbeat のたびに同じ通知を出さないため。
	var notifiedToken = '';

	// Set while the last save of the post was stopped as out of date.
	// 直前の本体の保存が、古い画面として止められている間だけ true。
	var postSaveStopped = false;

	/*
	 * True once this screen has actually held the lock. Heartbeat's renew() is `WHERE session_id = %s`,
	 * so a second screen that never got the lock is told "lost" on every beat (every 15 seconds).
	 * Reporting a loss only makes sense for a screen that had something to lose.
	 * この画面が実際にロックを握ったことがあるか。renew() は WHERE session_id = %s なので、ロックを一度も
	 * 取れていない2枚目の画面には毎回（15秒ごとに）「失った」が返る。失うものがあった画面にだけ知らせる。
	 */
	var hasHeldLock = false;
	var dialog      = null;
	var dialogParts = null;
	var retryAction = null;
	var overwriteAction = null;

	/**
	 * Creates a random ID.
	 * ランダムな ID を作る。
	 */
	function createId() {
		return ( window.crypto && crypto.randomUUID ) ? crypto.randomUUID() : ( 'edlk-' + Date.now() + '-' + Math.random().toString( 16 ).slice( 2 ) );
	}

	/**
	 * Builds the mark string (the format is in Etbs_Ecg_Save_Mark).
	 * 印の文字列を組み立てる（形式は Etbs_Ecg_Save_Mark にある）。
	 */
	function getMark() {
		return [ postId, screenMark.screen, screenMark.base, screenMark.hashes, screenMark.overwrite ].join( '.' );
	}

	/**
	 * Copies the current mark into the classic form. Core's preview submits the form without a submit
	 * event, so the field has to be right at all times.
	 * 今の印をクラシックのフォームに写す。コアのプレビューは submit イベントを起こさずに送信するので、
	 * 欄は常に正しくしておく必要がある。
	 */
	function syncMarkField() {
		var form  = document.getElementById( 'post' );
		var field = form && form.querySelector( 'input[name="edlk_mark"]' );
		if ( field ) { field.value = getMark(); }
	}

	/**
	 * Takes in the mark status from the lock check or Heartbeat. After this screen's own save, that save
	 * becomes the new starting point and any permission to overwrite is used up.
	 * ロック確認や Heartbeat で届いた印の状態を取り込む。自分の画面が保存した後は、その保存が新しい
	 * 出発点になり、上書きの許可は使い終わる。
	 */
	function applyMarkStatus( data ) {
		if ( ! data.base ) { return; }
		screenMark.base      = data.base;
		screenMark.hashes    = data.hashes;
		screenMark.overwrite = '';
		notifiedToken        = '';
		syncMarkField();
		clearNotice( 'edlk-stale' );
	}

	/**
	 * Tells the user, before they save, that the post was saved elsewhere. Once per save.
	 * ほかで保存されたことを、利用者が保存する前に知らせる。1回の保存につき1度だけ。
	 */
	function notifyStale( stale ) {
		if ( ! stale || stale.token === notifiedToken || stale.token === screenMark.overwrite ) { return; }
		notifiedToken = stale.token;
		// Keep the changed items last: that line has no full stop, and the block editor joins the lines into one string.
		// 変わった項目は最後に置く。この行だけ句点が無く、ブロックエディタでは全部の行が1つの文字列につながるため。
		showNotice( 'edlk-stale', '', [ stale.message, i18n.staleNotice, stale.changed ], { label: i18n.viewLatest, url: stale.viewUrl } );
	}

	/**
	 * Replaces every %1$s in a template with the name (one sentence may need the name more than once,
	 * so replacing only the first occurrence is not enough). The replacement is returned from a function
	 * so that a $& or $1 inside a display name is not read as a replacement pattern.
	 * テンプレートの %1$s をすべて名前に置換する（1文に名前が複数入る文があるため、最初の1個だけでは
	 * 足りない）。置換文字列は関数で返す。表示名に含まれる $& や $1 が置換パターンとして解釈されないようにするため。
	 */
	function fill( template, name ) {
		return template.replace( /%1\$s/g, function() { return name; } );
	}

	/**
	 * Creates an element with an optional class and text (textContent, so nothing is parsed as HTML).
	 * クラスとテキストを指定して要素を作る（textContent なので HTML としては解釈されない）。
	 */
	function makeElement( tag, className, text ) {
		var el = document.createElement( tag );
		if ( className ) { el.className = className; }
		if ( text ) { el.textContent = text; }
		return el;
	}

	/**
	 * Builds the dialog once and reuses it; the title and body are rewritten on every call.
	 * The padding lives on an inner div: with padding on the dialog itself, a click on the padding
	 * has e.target === dialog and would close it.
	 * ダイアログは1度だけ作って使い回す。中身（タイトル・本文）は呼び出しのたびに書き換える。
	 * padding は内側の div に持たせる（dialog 自体に持たせると、padding のクリックが e.target === dialog に
	 * なって閉じてしまう）。
	 */
	function buildDialog() {
		if ( dialog ) { return dialog; }

		dialog = makeElement( 'dialog', 'edlk-dialog' );
		dialog.id = 'edlk-lock-dialog';
		dialog.setAttribute( 'aria-labelledby', 'edlk-lock-dialog-title' );
		dialog.setAttribute( 'aria-describedby', 'edlk-lock-dialog-body' );

		var inner   = makeElement( 'div', 'edlk-dialog__inner' );
		var title   = makeElement( 'h2', 'edlk-dialog__title' );
		var body    = makeElement( 'div', 'edlk-dialog__body' );
		var admin   = makeElement( 'p', 'edlk-dialog__admin' );
		var buttons = makeElement( 'div', 'edlk-dialog__buttons' );
		var view    = makeElement( 'a', 'button button-primary', i18n.viewLatest );
		var replace = makeElement( 'button', 'button', i18n.overwriteButton );
		var close   = makeElement( 'button', 'button', i18n.closeButton );
		var retry   = makeElement( 'button', 'button button-primary', i18n.saveAgainButton );

		title.id   = 'edlk-lock-dialog-title';
		body.id    = 'edlk-lock-dialog-body';
		close.type = 'button';
		retry.type = 'button';

		// The dialog stays open behind the new tab, so the user can come back and decide.
		// 新しいタブを開いてもダイアログは残す（見てから戻って決められるように）。
		view.target  = '_blank';
		view.rel     = 'noopener noreferrer';
		replace.type = 'button';
		replace.addEventListener( 'click', function() {
			var action = overwriteAction;
			dialog.close();
			if ( action ) { action(); }
		} );

		close.addEventListener( 'click', function() { dialog.close(); } );
		retry.addEventListener( 'click', function() {
			var action = retryAction;
			dialog.close();
			if ( action ) { action(); }
		} );
		// The dialog has no padding of its own, so the only click that reaches it is on the ::backdrop (outside).
		// dialog 自体に padding は無いので、ここに届くクリックは ::backdrop（ダイアログの外）だけ。
		dialog.addEventListener( 'click', function( e ) { if ( e.target === dialog ) { dialog.close(); } } );

		buttons.appendChild( view );
		buttons.appendChild( replace );
		buttons.appendChild( close );
		buttons.appendChild( retry );
		inner.appendChild( title );
		inner.appendChild( body );
		inner.appendChild( admin );
		inner.appendChild( buttons );
		dialog.appendChild( inner );
		document.body.appendChild( dialog );

		dialogParts = { title: title, body: body, admin: admin, retryButton: retry, viewLink: view, overwriteButton: replace };
		return dialog;
	}

	/**
	 * Switches the dialog between "locked" and "out of date", which have different buttons.
	 * ダイアログを「ロック中」と「古い画面」で切り替える。並ぶボタンが違う。
	 */
	function setDialogMode( isStale ) {
		dialog.classList.toggle( 'edlk-dialog--stale', isStale );
		dialogParts.viewLink.hidden        = ! isStale;
		dialogParts.overwriteButton.hidden = ! isStale;
		dialogParts.retryButton.hidden     = isStale;
	}

	/**
	 * Shows the modal that says the post was saved elsewhere after this screen was opened.
	 * この画面を開いた後にほかで保存されたことを伝えるモーダルを出す。
	 *
	 * @param {Object}   stale     { token, message, changed, warning, viewUrl }
	 * @param {Function} overwrite Runs the save again after the user chose to overwrite / 上書きを選んだ後に保存をやり直す処理
	 */
	function showStaleModal( stale, overwrite ) {
		var d = buildDialog();
		setDialogMode( true );
		dialogParts.title.textContent = stale.message;
		setParagraphs( dialogParts.body, [ stale.changed, stale.warning ] );
		setAdminHint( dialogParts.admin, false );
		dialogParts.viewLink.href = stale.viewUrl;

		// The permission names this one save. If someone saves again before it is used, the server stops us again.
		// 許可はこの1回の保存に対するもの。使う前にまた誰かが保存していれば、サーバーがもう一度止める。
		overwriteAction = function() {
			screenMark.overwrite = stale.token;
			syncMarkField();
			overwrite();
		};

		if ( ! d.open ) { d.showModal(); }
		dialogParts.viewLink.focus();
	}

	/**
	 * Replaces the children of a container with one paragraph per line.
	 * コンテナの中身を、1行1段落で置き換える。
	 */
	function setParagraphs( container, lines ) {
		while ( container.firstChild ) { container.removeChild( container.firstChild ); }
		lines.forEach( function( line ) {
			container.appendChild( makeElement( 'p', '', line ) );
		} );
	}

	/**
	 * Shows administrators, and only them, the way to the settings screen where a lock can be released.
	 * It opens in a new tab and says so: in the same tab it would make the user throw away what the
	 * dialog just said is still on this screen.
	 * 管理者にだけ、ロックを強制解除できる設定画面への導線を出す。同じタブで開くと、直前に
	 * 「内容はこの画面に残っています」と言った内容を自分で破棄させることになるので、必ず新しいタブで開き、
	 * その旨を添える。
	 */
	function setAdminHint( container, visible ) {
		while ( container.firstChild ) { container.removeChild( container.firstChild ); }
		container.hidden = ! visible;
		if ( ! visible ) { return; }

		var link = makeElement( 'a', '', i18n.adminLink );
		link.href   = EdlkData.settingsUrl;
		link.target = '_blank';
		link.rel    = 'noopener noreferrer';

		container.appendChild( document.createTextNode( i18n.adminHint + ' ' ) );
		container.appendChild( link );
		container.appendChild( document.createTextNode( ' ' + i18n.newTab ) );
	}

	/**
	 * Shows the modal that says the save was stopped.
	 * 保存を止めたことを伝えるモーダルを出す。
	 *
	 * @param {Object}   info  { holderName, holderIsSelf }
	 * @param {Function} retry What "Save again" runs / 「もう一度保存」で実行する処理
	 */
	function showLockedModal( info, retry ) {
		var d    = buildDialog();
		var name = info.holderName;
		setDialogMode( false );

		if ( info.holderIsSelf ) {
			dialogParts.title.textContent = i18n.selfTitle;
			setParagraphs( dialogParts.body, [ fill( i18n.selfBody, name ), i18n.stillHere, i18n.selfAction ] );
			setAdminHint( dialogParts.admin, false );
		} else if ( name ) {
			dialogParts.title.textContent = fill( i18n.otherTitle, name );
			setParagraphs( dialogParts.body, [ fill( i18n.otherBody, name ), i18n.stillHere, fill( i18n.otherAction, name ) ] );
			setAdminHint( dialogParts.admin, !! EdlkData.settingsUrl );
		} else {
			// The holder is a deleted user and has no name. The other party cannot be identified, so no action is suggested.
			// 保持者が削除済みのユーザーで名前が分からない。相手を特定できないので、行動は案内しない。
			dialogParts.title.textContent = i18n.unknownTitle;
			setParagraphs( dialogParts.body, [ i18n.unknownBody, i18n.stillHere ] );
			setAdminHint( dialogParts.admin, false );
		}

		retryAction = retry;

		// showModal() on an open dialog throws InvalidStateError (a rapid double click on a save button does this).
		// 開いているダイアログへの showModal() は InvalidStateError を投げる（保存ボタンの連打で起きる）。
		if ( ! d.open ) { d.showModal(); }

		/*
		 * showModal() focuses the first focusable descendant. In this dialog the DOM order is
		 * administrator link -> Close -> Save again, so the focus lands on an informational link
		 * rather than an action, which is unexpected for a keyboard user, and its focus ring wraps
		 * awkwardly across the link's two lines. Put the focus on the primary action instead.
		 * NOTE: the `retry` parameter of this function is the callback, NOT the button. The button
		 * lives in buildDialog() and is handed over through dialogParts.retryButton.
		 * showModal() は最初のフォーカス可能な子要素にフォーカスする。このダイアログの DOM 順は
		 * 管理者リンク → Close → もう一度保存 なので、操作ではなく説明のリンクにフォーカスが当たる。
		 * キーボード利用者にとって予想外で、2行にまたがるリンクのフォーカスリングも収まりが悪い。
		 * 主操作に寄せる。
		 * ★ この関数の引数 `retry` は**コールバック**であってボタンではない。ボタンは buildDialog() の
		 * 中にあり、dialogParts.retryButton 経由で受け取る。ここを取り違えると、typeof ガードに
		 * 阻まれて無言で何も起きない（実機で発覚した）。
		 */
		dialogParts.retryButton.focus();
	}

	/**
	 * Shows a warning notice at the top of the screen. The PHP admin_notices are effectively invisible
	 * in the block editor, so both editors get their notice from JS.
	 * 画面上部に警告の通知を出す。ブロックエディタでは PHP の admin_notices は実質見えないので、
	 * 両エディタとも JS で出す。
	 *
	 * @param {string}   id    Notice ID; a notice with the same ID is replaced / 通知の ID（同じ ID の通知は置き換える）
	 * @param {string}   title Bold heading; not used in the block editor, whose notice is one string / 太字の見出し。ブロックエディタの通知は1つの文字列なので使わない
	 * @param {string[]} lines Body lines / 本文
	 * @param {Object}   link  Optional { label, url }, opened in a new tab / 任意。新しいタブで開くリンク
	 */
	function showNotice( id, title, lines, link ) {
		if ( document.body.classList.contains( 'block-editor-page' ) ) {
			try {
				var notices = window.wp && wp.data && wp.data.dispatch( 'core/notices' );
				if ( notices && notices.createWarningNotice ) {
					notices.createWarningNotice( lines.join( ' ' ), {
						id: id,
						isDismissible: true,
						// A notice action with a URL opens in the same tab and would leave the edit screen.
						// url を渡すと同じタブで開き、編集画面から離れてしまう。
						actions: link ? [ { label: link.label, onClick: function() { window.open( link.url, '_blank', 'noopener,noreferrer' ); } } ] : []
					} );
					return;
				}
			} catch ( err ) {
				// When the store is unavailable, fall through to the ordinary notice below.
				// ストアが使えないときは、下の通常の通知に落とす。
			}
		}

		$( '#' + id ).remove();
		var $notice = $( '<div class="notice notice-warning is-dismissible edlk-notice" role="alert"></div>' ).attr( 'id', id );
		if ( title ) {
			$notice.append( $( '<p></p>' ).append( $( '<strong></strong>' ).text( title ) ) );
		}
		lines.forEach( function( line ) {
			$notice.append( $( '<p></p>' ).text( line ) );
		} );
		if ( link ) {
			$notice.append( $( '<p></p>' ).append( $( '<a target="_blank" rel="noopener noreferrer"></a>' ).attr( 'href', link.url ).text( link.label ) ) );
		}

		var $anchor = $( '.wp-header-end' ).first();
		if ( $anchor.length ) {
			$anchor.after( $notice );
		} else {
			$( '#wpbody-content' ).prepend( $notice );
		}
		// Core's common.js adds the close button to an .is-dismissible notice that was added later.
		// コアの common.js が、動的に足された .is-dismissible の通知に閉じるボタンを付ける。
		$( document ).trigger( 'wp-notice-added' );
	}

	/**
	 * Removes a notice made by showNotice(), in both editors. A notice that says "you cannot save" must not
	 * outlive the situation it describes.
	 * showNotice() で出した通知を、両エディタから消す。「保存できません」と言う通知が、その状況が
	 * 終わったあとも残り続けてはいけない。
	 */
	function clearNotice( id ) {
		try {
			var notices = window.wp && wp.data && wp.data.dispatch( 'core/notices' );
			if ( notices && notices.removeNotice ) { notices.removeNotice( id ); }
		} catch ( err ) {
			// When the store is unavailable there is no block-editor notice to remove.
			// ストアが使えないときは、ブロックエディタ側に消す通知が無い。
		}
		$( '#' + id ).remove();
	}

	/**
	 * Tries to acquire the lock (keeps it if already held; returns the holder if someone else has it).
	 * The callback receives { ok, locked, holderName, holderIsSelf, stale }; ok means the server answered
	 * properly, and stale is set when the post was saved elsewhere after this screen was opened.
	 * ロック取得を試みる（既に保持していれば維持、他者保持中ならその情報を返す）。
	 * callback には { ok, locked, holderName, holderIsSelf, stale } を渡す。ok は「サーバから正しい応答が
	 * 返った」。stale は、この画面を開いた後にほかで保存されていたときに入る。
	 */
	function acquire( callback ) {
		$.post( EdlkData.ajaxUrl, {
			action:     'edlk_acquire',
			nonce:      EdlkData.nonce,
			post_id:    postId,
			session_id: sessionId,
			edlk_mark:  getMark()
		} ).done( function( res ) {
			if ( ! res || ! res.success ) {
				callback( { ok: false, locked: false, holderName: '', holderIsSelf: false } );
				return;
			}
			var result = {
				ok:           true,
				locked:       !! res.data.locked,
				holderName:   res.data.holderName || '',
				holderIsSelf: !! res.data.holderIsSelf,
				stale:        res.data.stale || null
			};
			applyMarkStatus( res.data );
			if ( ! result.locked ) {
				hasHeldLock = true;
				// The lock is ours now, so neither "open in another edit screen" nor "taken over" is true any more.
				// ロックはこの画面のものになったので、「別の編集画面で開かれている」も「奪われた」ももう偽になる。
				clearNotice( 'edlk-self-lock' );
				clearNotice( 'edlk-lock-lost' );
			}
			callback( result );
		} ).fail( function() {
			// On a network error the save is left to the server-side gate.
			// 通信エラー時は保存自体はサーバー側ゲートに委ねる
			callback( { ok: false, locked: false, holderName: '', holderIsSelf: false } );
		} );
	}

	/**
	 * Runs a save action after checking the lock and whether this screen is out of date. When either
	 * check fails, shows the modal, and its save button starts over from the same checks.
	 * 保存系の操作を、ロックと「画面が古くないか」の確認つきで実行する。どちらかで止まったら
	 * モーダルを出し、そこからの保存は同じ確認からやり直す。
	 */
	function attempt( proceed ) {
		acquire( function( result ) {
			if ( result.locked ) {
				showLockedModal( result, function() { attempt( proceed ); } );
				return;
			}
			if ( result.stale ) {
				showStaleModal( result.stale, function() { attempt( proceed ); } );
				return;
			}
			proceed();
		} );
	}

	/* ---------- Try to acquire the lock on load / 初回ロード時にロック取得を試みる ---------- */
	acquire( function( result ) {
		// Only when another edit screen of the same account already holds the lock. When another user holds it,
		// core shows its own full-screen modal, so this would be a duplicate.
		// 同じアカウントの別の編集画面が先にロックを握っている場合だけ知らせる。他のユーザーが握っている場合は
		// コアが全画面のモーダルを出しているので、二重にしない。
		if ( result.locked && result.holderIsSelf ) {
			showNotice( 'edlk-self-lock', '', [
				fill( i18n.selfNoticeLine1, result.holderName ),
				i18n.selfNoticeLine2
			] );
		}
		// The page may have come from the browser's cache, already out of date.
		// ブラウザのキャッシュから出た画面は、開いた時点ですでに古いことがある。
		notifyStale( result.stale );
	} );

	/* ---------- Extend by Heartbeat and watch for a lost lock / Heartbeatで延長し、途中でロックを失っていないか監視 ---------- */
	$( document ).on( 'heartbeat-send.edlk', function( e, data ) {
		data.edlk = { post_id: postId, session_id: sessionId, mark: getMark() };
	} );
	$( document ).on( 'heartbeat-tick.edlk', function( e, data ) {
		if ( ! data || ! data.edlk ) { return; }
		applyMarkStatus( data.edlk );
		notifyStale( data.edlk.stale );
		if ( ! data.edlk.lost ) { return; }
		// When another user takes over, core's post-taken-over dialog and revision saving deal with it, so stay
		// quiet. Only a takeover by another edit screen of the same account is reported.
		// 他のユーザーに奪われた場合はコアの post-taken-over ダイアログとリビジョン保存が面倒を見るので、
		// ここでは黙る。同じアカウントの別の編集画面に奪われた場合だけ知らせる。
		if ( ! hasHeldLock || ! data.edlk.holderIsSelf ) { return; }
		// Stay "lost" until the lock is won back, so later beats (every 15 seconds) do not repeat the notice.
		// 取り戻すまでは失ったまま。以後の beat（15秒ごと）で同じ通知を繰り返さない。
		hasHeldLock = false;
		showNotice( 'edlk-lock-lost', i18n.lostTitle, [
			fill( i18n.lostBody, data.edlk.holderName || '' ),
			i18n.stillHere,
			i18n.lostAction
		] );
	} );

	/* ---------- Release explicitly on leaving / 離脱時にロックを明示解放 ---------- */
	// A navigation caused by saving does not release here; the server-side save_post handles it.
	// 保存によるページ遷移では解放しない（サーバー側save_postでの解放に任せる）
	var isSubmitting = false;

	window.addEventListener( 'beforeunload', function() {
		if ( isSubmitting ) { return; }
		if ( navigator.sendBeacon ) {
			var fd = new FormData();
			fd.append( 'action', 'edlk_release' );
			fd.append( 'nonce', EdlkData.nonce );
			fd.append( 'post_id', postId );
			fd.append( 'session_id', sessionId );
			navigator.sendBeacon( EdlkData.ajaxUrl, fd );
		}
	} );

	/* ---------- Classic editor: gate the submit of #post / クラシックエディタ: #post のsubmitをゲート ---------- */
	var classicForm = document.getElementById( 'post' );
	if ( classicForm ) {
		var hidden = document.createElement( 'input' );
		hidden.type  = 'hidden';
		hidden.name  = 'edlk_session_id';
		hidden.value = sessionId;
		classicForm.appendChild( hidden );
		syncMarkField();

		classicForm.addEventListener( 'submit', function( e ) {
			e.preventDefault();

			/*
			 * HTMLFormElement.submit() has no submitter, so the pressed button's name and value never
			 * reach $_POST. Core reads $_POST['publish'] both to move a draft to "publish"
			 * (_wp_translate_postdata) and to pick the admin notice, so without carrying it over a
			 * draft's "Publish" saves as a draft AND still reports "Post updated." -- the user has no
			 * way to notice. Take the submitter and re-add it as a hidden field.
			 * HTMLFormElement.submit() は submitter を持たないため、押されたボタンの name/value が
			 * $_POST に乗らない。コアは $_POST['publish'] を見て下書きを公開へ移し
			 * （_wp_translate_postdata）、管理画面のメッセージもこれで選ぶので、引き継がないと
			 * 下書きの「公開」が下書きのまま保存されたうえ「投稿を更新しました。」と出る。
			 * 利用者には気づく手段が無い。submitter を hidden として付け直す。
			 */
			var submitter = e.submitter;
			if ( ! submitter ) {
				// Older browsers have no e.submitter. Only accept a focused element that really is a
				// submit control, so that pressing Enter in a text field does not duplicate its value.
				// 古いブラウザには e.submitter が無い。テキスト欄で Enter を押したときにその値を
				// 二重に送らないよう、フォーカスされている要素が送信コントロールのときだけ採る。
				var active = document.activeElement;
				if ( active && classicForm.contains( active ) &&
					( 'submit' === active.type || 'BUTTON' === active.tagName ) ) {
					submitter = active;
				}
			}

			attempt( function() {
				if ( submitter && submitter.name ) {
					var carried   = document.createElement( 'input' );
					carried.type  = 'hidden';
					carried.name  = submitter.name;
					carried.value = submitter.value;
					classicForm.appendChild( carried );
				}
				isSubmitting = true;
				// submit() does not fire the submit event again, so the gate is not re-entered.
				// submit()経由はsubmitイベントを再発火しないためガードを再帰しない
				classicForm.submit();
			} );
		} );
	}

	/* ---------- Block editor: gate clicks on the save buttons / Gutenberg: 保存系ボタンのクリックをゲート ---------- */
	var GUARD_SELECTOR = '.editor-post-save-draft, .editor-post-publish-button, .editor-post-publish-panel__header-publish-button .editor-post-publish-button';

	document.addEventListener( 'click', function( e ) {
		var el = e.target.closest( GUARD_SELECTOR );
		if ( ! el || el.getAttribute( 'data-edlk-bypass' ) === '1' ) { return; }

		e.preventDefault();
		e.stopImmediatePropagation();

		attempt( function() {
			// The modal's "Save again" can come back long after the click, and the block editor may have
			// re-mounted the button by then. A detached element's click() does nothing and throws nothing,
			// so look the button up again when the one we captured is no longer in the document.
			// モーダルの「もう一度保存」は最初のクリックからかなり後に返ってくることがあり、その間に
			// ブロックエディタがボタンを作り直していることがある。DOM から切り離された要素の click() は
			// 何も起きず例外も出ないため、捕まえた要素が文書内に無ければ引き直す。
			var target = document.body.contains( el ) ? el : document.querySelector( GUARD_SELECTOR );
			if ( ! target ) { return; }
			target.setAttribute( 'data-edlk-bypass', '1' );
			target.click();
			target.removeAttribute( 'data-edlk-bypass' );
		} );
	}, true );

	/* ---------- Block editor: send the session ID and the mark with REST saves (for the server-side gates) / Gutenberg: REST保存リクエストに session_id と画面の印を付与（サーバー側ゲート用） ---------- */
	/**
	 * Tells whether an apiFetch request saves this post itself (not an autosave, not another post).
	 * apiFetch のリクエストが、この投稿本体の保存かどうかを返す（自動保存や別の投稿は含まない）。
	 */
	function isPostSave( options ) {
		var target = ( options.path || options.url || '' ).split( '?' )[ 0 ];
		var tail   = '/' + EdlkData.restBase + '/' + postId;
		return /^(PUT|POST|PATCH)$/i.test( options.method || '' ) && target.slice( -tail.length ) === tail;
	}

	if ( window.wp && wp.apiFetch ) {
		wp.apiFetch.use( function( options, next ) {
			options.headers = options.headers || {};
			options.headers[ 'X-Edlk-Session' ] = sessionId;
			options.headers[ 'X-Edlk-Mark' ]    = getMark();

			// WordPress 6.3 and earlier send the meta boxes even when the save of the post was stopped.
			// Sending them would write half of a stopped save, and make this screen the last one to save.
			// WordPress 6.3 以前は、本体の保存が止まってもメタボックスを送る。送ると、止めた保存の半分だけが
			// 書き込まれ、しかもこの画面が「最後に保存した画面」になってしまう。
			if ( postSaveStopped && /[?&]meta-box-loader=/.test( options.url || '' ) ) {
				return Promise.reject( { code: 'edlk_stale', message: '' } );
			}
			if ( ! isPostSave( options ) ) { return next( options ); }

			return next( options ).then( function( response ) {
				postSaveStopped = false;
				// Ask for the new starting point now instead of waiting for the next beat.
				// 次の beat を待たずに、新しい出発点を受け取る。
				if ( wp.heartbeat && wp.heartbeat.connectNow ) { wp.heartbeat.connectNow(); }
				return response;
			}, function( error ) {
				// Saves that skip the button (a keyboard shortcut, for example) are stopped by the server.
				// ボタンを通らない保存（キーボードなど）は、サーバーが止める。
				if ( error && 'edlk_stale' === error.code && error.data && error.data.stale ) {
					postSaveStopped = true;
					showStaleModal( error.data.stale, function() {
						attempt( function() { wp.data.dispatch( 'core/editor' ).savePost(); } );
					} );
				}
				throw error;
			} );
		} );
	}

	/* ---------- Block editor: send the session ID with the meta box save too / Gutenberg: メタボックス保存にも session_id を付与 ---------- */
	/*
	 * After its REST save the block editor posts the meta boxes to post.php?meta-box-loader=1 as a
	 * separate request that is not a REST request. It builds the body from the fields of
	 * .metabox-base-form (plus one form per meta box location). The X-Edlk-Session header above is on
	 * this request as well (core sends it with apiFetch), but the server-side gate for non-REST saves
	 * reads the session ID from the posted field only, so it has to be in the form. Without it the
	 * gate cannot tell this screen from another edit screen of the same account, and lets the request
	 * through on the account alone (the fallback in edlk_pre_post_update_gate()). 1.2.0 stopped it
	 * there instead, and the block editor shows nothing when that happens: what was typed into the
	 * meta boxes was just lost.
	 * ブロックエディタは REST 保存のあと、メタボックスを post.php?meta-box-loader=1 へ、REST ではない
	 * 別のリクエストとして送る。本文は .metabox-base-form の欄（＋メタボックスの位置ごとのフォーム）から
	 * 組み立てられる。上の X-Edlk-Session ヘッダはこのリクエストにも付く（コアは apiFetch で送る）が、
	 * REST 以外の保存を見るサーバ側のゲートは、セッション ID を POST の欄からしか読まない。だから欄として
	 * フォームに入れる。無いと、ゲートはこの画面を同じアカウントの別の編集画面と見分けられず、アカウントの
	 * 一致だけで通す（edlk_pre_post_update_gate() の代替判定）。1.2.0 はここで止めていた。そのとき
	 * ブロックエディタは何も表示しないので、メタボックスに入力した内容だけが黙って失われていた。
	 */
	function addSessionToMetaBoxForm() {
		var metaBoxForm = document.querySelector( '.metabox-base-form' );
		if ( ! metaBoxForm || metaBoxForm.querySelector( 'input[name="edlk_session_id"]' ) ) { return; }
		var metaBoxHidden   = document.createElement( 'input' );
		metaBoxHidden.type  = 'hidden';
		metaBoxHidden.name  = 'edlk_session_id';
		metaBoxHidden.value = sessionId;
		metaBoxForm.appendChild( metaBoxHidden );
	}
	// Core prints the form before the footer scripts, so it is normally there already. The second call
	// covers a page where this script was moved ahead of it.
	// コアはこのフォームをフッターのスクリプトより前に出力するので、通常はもう存在する。2回目は、
	// このスクリプトがフォームより前に移された画面のため。
	addSessionToMetaBoxForm();
	document.addEventListener( 'DOMContentLoaded', addSessionToMetaBoxForm );

} )( jQuery );
