/**
 * WPMind Workflow / unified tasks admin handlers.
 *
 * @package WPMind
 * @since 0.14.0
 */
( function( $ ) {
	'use strict';

	var Admin = window.WPMindAdmin || ( window.WPMindAdmin = {} );
	var Toast = Admin.Toast || {
		success: function() {},
		error: function() {},
		info: function() {}
	};
	var cfg = window.wpmindWorkflow || {};
	var i18n = cfg.i18n || {};

	function errText( res, fallback ) {
		return ( res && res.data && res.data.message ) || fallback || i18n.error || '操作失败，请稍后重试';
	}

	function netErrText() {
		return i18n.networkError || '网络错误，请检查连接后重试';
	}

	function esc( s ) {
		return $( '<div/>' ).text( s == null ? '' : String( s ) ).html();
	}

	function snapshotFmt( v ) {
		if ( v == null || v === '' ) {
			return '';
		}
		if ( typeof v === 'object' ) {
			try {
				var parts = [];
				if ( v.excerpt ) { parts.push( '摘要:' + String( v.excerpt ).slice( 0, 40 ) ); }
				if ( v.seo_description ) { parts.push( 'SEO:' + String( v.seo_description ).slice( 0, 40 ) ); }
				if ( v.tags && v.tags.length ) { parts.push( '标签:' + v.tags.slice( 0, 3 ).join( ',' ) ); }
				if ( v.category ) { parts.push( '分类:' + v.category ); }
				if ( v.faq && v.faq.length ) { parts.push( 'FAQ×' + v.faq.length ); }
				if ( v.source ) { parts.push( '来源:' + v.source ); }
				return parts.length ? parts.join( ' | ' ) : JSON.stringify( v ).slice( 0, 120 );
			} catch ( e ) {
				return '[object]';
			}
		}
		return String( v );
	}

	function summaryText( s ) {
		s = s || {};
		return '候选 ' + ( s.candidates || 0 ) +
			' / 预览 ' + ( s.previewed || 0 ) +
			' / 通过 ' + ( s.approved || 0 ) +
			' / 拒绝 ' + ( s.rejected || 0 ) +
			' / 已写 ' + ( s.applied || 0 ) +
			' / 撤销 ' + ( s.undone || 0 ) +
			' / 错 ' + ( s.errors || 0 );
	}

	// 任务状态 → kit pill（与 templates/admin/views/workflow.php 的 PHP 映射一致）。
	var TASK_PILLS = {
		draft:          [ '草稿', 'mute' ],
		dry_run:        [ '预演完成', 'warn' ],
		pending_review: [ '待审核', 'warn' ],
		applied:        [ '已写入', 'ok' ],
		cancelled:      [ '已取消', 'mute' ],
		undone:         [ '已撤销', 'mute' ]
	};
	var ITEM_PILLS = {
		pending:   [ '待处理', 'mute' ],
		previewed: [ '待审核', 'warn' ],
		approved:  [ '已批准', '' ],
		rejected:  [ '已驳回', 'bad' ],
		applied:   [ '已写入', 'ok' ],
		undone:    [ '已撤销', 'mute' ],
		skipped:   [ '已跳过', 'mute' ],
		error:     [ '错误', 'bad' ]
	};

	function taskTypeLabel( type ) {
		return type === 'meta_bulk' ? 'Meta 批量' : 'Alt 批量';
	}

	function microTagTone( state ) {
		if ( state === 'ok' || state === 'warn' || state === 'bad' || state === 'accent' ) {
			return ' is-' + state;
		}
		return '';
	}

	function taskPill( status ) {
		var p = TASK_PILLS[ status ] || [ status || '', 'mute' ];
		return '<span class="wenpai-micro-tag' + microTagTone( p[1] ) + '">' + esc( p[0] ) + '</span>';
	}

	function itemPill( status, errorMessage ) {
		var p = ITEM_PILLS[ status ] || [ status || '', 'mute' ];
		var html = '<span class="wenpai-micro-tag' + microTagTone( p[1] ) + '">' + esc( p[0] ) + '</span>';
		if ( errorMessage ) {
			html += ' <span class="meta">' + esc( errorMessage ) + '</span>';
		}
		return html;
	}

	// 列表「进度」列：草稿未开始；其余 通过 X/Y · 错 N。
	function progressText( t ) {
		var s = ( t && t.summary ) || {};
		if ( t && t.status === 'draft' ) {
			return '未开始';
		}
		if ( t && t.status === 'cancelled' ) {
			return '已取消';
		}
		return '通过 ' + ( s.approved || 0 ) + '/' + ( s.candidates || 0 ) + ' · 错 ' + ( s.errors || 0 );
	}

	var Workflow = {
		currentTaskId: 0,
		currentTask: null,

		init: function() {
			var self = this;
			$( '#wpmind-workflow-alt-create' ).on( 'click', function() {
				self.createAltTask();
			} );
			$( '#wpmind-workflow-meta-create' ).on( 'click', function() {
				self.createMetaTask();
			} );
			$( '#wpmind-workflow-alt-dryrun' ).on( 'click', function() {
				self.dryRunLoop();
			} );
			$( '#wpmind-workflow-meta-dryrun' ).on( 'click', function() {
				self.metaDryRunLoop();
			} );
			$( '#wpmind-workflow-meta-submit-review' ).on( 'click', function() {
				self.metaSubmitReview();
			} );
			$( '#wpmind-workflow-meta-apply' ).on( 'click', function() {
				self.metaApplyLoop();
			} );
			$( '#wpmind-workflow-meta-undo' ).on( 'click', function() {
				self.metaUndoApplied();
			} );
			$( '#wpmind-workflow-alt-submit-review' ).on( 'click', function() {
				self.submitReview();
			} );
			$( '#wpmind-workflow-alt-apply' ).on( 'click', function() {
				self.applyLoop();
			} );
			$( '#wpmind-workflow-alt-undo' ).on( 'click', function() {
				self.undoApplied();
			} );
			$( '#wpmind-workflow-refresh' ).on( 'click', function() {
				self.refreshList();
			} );
			$( document ).on( 'click', '.wpmind-workflow-view', function() {
				self.loadTask( parseInt( $( this ).data( 'task-id' ), 10 ) || 0 );
			} );
			$( document ).on( 'click', '.wpmind-workflow-approve', function() {
				var oid = parseInt( $( this ).data( 'object-id' ), 10 ) || 0;
				self.reviewOne( oid, 'approve' );
			} );
			$( document ).on( 'click', '.wpmind-workflow-reject', function() {
				var oid = parseInt( $( this ).data( 'object-id' ), 10 ) || 0;
				self.reviewOne( oid, 'reject' );
			} );
			$( '#wpmind-workflow-approve-all' ).on( 'click', function() {
				self.reviewAll( 'approve' );
			} );
			$( '#wpmind-workflow-reject-all' ).on( 'click', function() {
				self.reviewAll( 'reject' );
			} );

			// Media tab shortcut buttons (optional).
			$( '#wpmind-media-workflow-create' ).on( 'click', function() {
				self.createAltTask();
			} );
			$( '#wpmind-media-workflow-dryrun' ).on( 'click', function() {
				self.dryRunLoop();
			} );

			// 载入最新一条任务作为「当前任务」（焦点卡 + 操作按钮联动）。
			var $first = $( '#wpmind-workflow-task-table tbody tr[data-task-id]' ).first();
			if ( $first.length ) {
				self.loadTask( parseInt( $first.data( 'task-id' ), 10 ) || 0 );
			}
		},

		setActionButtons: function( task ) {
			var has = !! this.currentTaskId;
			var type = task && task.type ? task.type : '';
			var isAlt = type === 'alt_bulk';
			var isMeta = type === 'meta_bulk';
			$( '#wpmind-workflow-alt-dryrun, #wpmind-media-workflow-dryrun' ).prop( 'disabled', ! ( has && isAlt ) );
			$( '#wpmind-workflow-meta-dryrun' ).prop( 'disabled', ! ( has && isMeta ) );
			$( '#wpmind-workflow-alt-submit-review' ).prop( 'disabled', ! ( has && isAlt ) );
			$( '#wpmind-workflow-alt-apply' ).prop( 'disabled', ! ( has && isAlt ) );
			$( '#wpmind-workflow-alt-undo' ).prop( 'disabled', ! ( has && isAlt ) );
			$( '#wpmind-workflow-meta-submit-review' ).prop( 'disabled', ! ( has && isMeta ) );
			$( '#wpmind-workflow-meta-apply' ).prop( 'disabled', ! ( has && isMeta ) );
			$( '#wpmind-workflow-meta-undo' ).prop( 'disabled', ! ( has && isMeta ) );
			if ( ! task ) {
				return;
			}
			var status = task.status || '';
			var s = task.summary || {};
			var approvedCount = s.approved || 0;
			var appliedCount = s.applied || 0;
			if ( isAlt ) {
				$( '#wpmind-workflow-alt-submit-review' ).prop(
					'disabled',
					! ( status === 'dry_run' && ( s.previewed || 0 ) > 0 )
				);
				$( '#wpmind-workflow-alt-apply' )
					.prop( 'disabled', ! ( approvedCount > 0 ) )
					.attr( 'data-wenpai-confirm', '确认将已批准的 ' + approvedCount + ' 条 Alt 文本写入媒体附件？' );
				$( '#wpmind-workflow-alt-undo' )
					.prop( 'disabled', ! ( appliedCount > 0 ) )
					.attr( 'data-wenpai-confirm', '确认撤销已写入的 ' + appliedCount + ' 条 Alt 文本并恢复原值？' );
			}
			if ( isMeta ) {
				$( '#wpmind-workflow-meta-submit-review' ).prop(
					'disabled',
					! ( status === 'dry_run' && ( s.previewed || 0 ) > 0 )
				);
				$( '#wpmind-workflow-meta-apply' )
					.prop( 'disabled', ! ( approvedCount > 0 ) )
					.attr( 'data-wenpai-confirm', '确认将已批准的 ' + approvedCount + ' 条元数据写入文章？' );
				$( '#wpmind-workflow-meta-undo' )
					.prop( 'disabled', ! ( appliedCount > 0 ) )
					.attr( 'data-wenpai-confirm', '确认撤销已写入的 ' + appliedCount + ' 条文章元数据？' );
			}
			// 焦点卡操作组按任务类型显隐（alt_bulk / meta_bulk）。
			$( '.wpmind-workflow-actset' ).each( function() {
				$( this ).prop( 'hidden', ! ( type !== '' && type === $( this ).data( 'type' ) ) );
			} );
		},

		createAltTask: function() {
			var self = this;
			var $btn = $( '#wpmind-workflow-alt-create, #wpmind-media-workflow-create' );
			$btn.prop( 'disabled', true );
			$( '#wpmind-workflow-status' ).text( i18n.creating || '…' );

			$.post( wpmindData.ajaxurl, {
				action: 'wpmind_workflow_alt_create',
				nonce: wpmindData.nonce
			} ).done( function( res ) {
				if ( ! res.success ) {
					Toast.error( errText( res ) );
					return;
				}
				self.currentTaskId = res.data.task.id;
				self.currentTask = res.data.task;
				self.setActionButtons( res.data.task );
				Toast.success( res.data.message || i18n.ok || '操作成功' );
				$( '#wpmind-workflow-status' ).text( res.data.message || '' );
				self.refreshList();
				self.renderItems( res.data.task );
			} ).fail( function() {
				Toast.error( netErrText() );
			} ).always( function() {
				$btn.prop( 'disabled', false );
			} );
		},


		createMetaTask: function() {
			var self = this;
			var $btn = $( '#wpmind-workflow-meta-create' );
			$btn.prop( 'disabled', true );
			$( '#wpmind-workflow-status' ).text( i18n.metaCreating || i18n.creating || '…' );

			$.post( wpmindData.ajaxurl, {
				action: 'wpmind_workflow_meta_create',
				nonce: wpmindData.nonce
			} ).done( function( res ) {
				if ( ! res.success ) {
					Toast.error( errText( res ) );
					return;
				}
				self.currentTaskId = res.data.task.id;
				self.currentTask = res.data.task;
				self.setActionButtons( res.data.task );
				Toast.success( res.data.message || i18n.ok || '操作成功' );
				$( '#wpmind-workflow-status' ).text( res.data.message || '' );
				self.refreshList();
				self.renderItems( res.data.task );
			} ).fail( function() {
				Toast.error( netErrText() );
			} ).always( function() {
				$btn.prop( 'disabled', false );
			} );
		},

		metaDryRunLoop: function() {
			var self = this;
			if ( ! self.currentTaskId ) {
				Toast.error( i18n.noTask || '请先创建或选择一个任务' );
				return;
			}
			var $btn = $( '#wpmind-workflow-meta-dryrun' );
			$btn.prop( 'disabled', true );
			$( '#wpmind-workflow-status' ).text( i18n.metaDryRunning || i18n.dryRunning || '…' );

			function round() {
				$.post( wpmindData.ajaxurl, {
					action: 'wpmind_workflow_meta_dry_run',
					nonce: wpmindData.nonce,
					task_id: self.currentTaskId
				} ).done( function( res ) {
					if ( ! res.success ) {
						Toast.error( errText( res ) );
						$btn.prop( 'disabled', false );
						return;
					}
					self.renderItems( res.data.task );
					self.refreshList();
					if ( res.data.done ) {
						var doneMsg = i18n.metaDone || i18n.done || '预演完成';
						Toast.success( doneMsg );
						$( '#wpmind-workflow-status' ).text( doneMsg );
						self.setActionButtons( res.data.task );
						$btn.prop( 'disabled', false );
					} else {
						round();
					}
				} ).fail( function() {
					Toast.error( netErrText() );
					$btn.prop( 'disabled', false );
				} );
			}
			round();
		},

		metaSubmitReview: function() {
			var self = this;
			if ( ! self.currentTaskId ) {
				return;
			}
			$( '#wpmind-workflow-status' ).text( i18n.submitting || '…' );
			$.post( wpmindData.ajaxurl, {
				action: 'wpmind_workflow_meta_submit_review',
				nonce: wpmindData.nonce,
				task_id: self.currentTaskId
			} ).done( function( res ) {
				if ( ! res.success ) {
					Toast.error( errText( res ) );
					return;
				}
				self.renderItems( res.data.task );
				self.refreshList();
				var reviewMsg = i18n.submittedReview || '已提交审核';
				Toast.success( reviewMsg );
				$( '#wpmind-workflow-status' ).text( reviewMsg );
			} ).fail( function() {
				Toast.error( netErrText() );
			} );
		},

		metaApplyLoop: function() {
			var self = this;
			if ( ! self.currentTaskId ) {
				return;
			}
			var $btn = $( '#wpmind-workflow-meta-apply' );
			$btn.prop( 'disabled', true );
			$( '#wpmind-workflow-status' ).text( i18n.applying || '…' );

			function round() {
				$.post( wpmindData.ajaxurl, {
					action: 'wpmind_workflow_meta_apply',
					nonce: wpmindData.nonce,
					task_id: self.currentTaskId
				} ).done( function( res ) {
					if ( ! res.success ) {
						Toast.error( errText( res ) );
						$btn.prop( 'disabled', false );
						return;
					}
					self.renderItems( res.data.task );
					self.refreshList();
					if ( res.data.done ) {
						var applyMsg = i18n.applyDone || '写入完成';
						Toast.success( applyMsg );
						$( '#wpmind-workflow-status' ).text( applyMsg );
						self.setActionButtons( res.data.task );
					} else {
						round();
					}
				} ).fail( function() {
					Toast.error( netErrText() );
					$btn.prop( 'disabled', false );
				} );
			}
			round();
		},

		metaUndoApplied: function() {
			var self = this;
			if ( ! self.currentTaskId ) {
				return;
			}
			$( '#wpmind-workflow-status' ).text( i18n.undoing || '…' );
			$.post( wpmindData.ajaxurl, {
				action: 'wpmind_workflow_meta_undo',
				nonce: wpmindData.nonce,
				task_id: self.currentTaskId
			} ).done( function( res ) {
				if ( ! res.success ) {
					Toast.error( errText( res ) );
					return;
				}
				var undoMsg = i18n.undoDone || '已撤销写入';
				Toast.success( undoMsg );
				$( '#wpmind-workflow-status' ).text( undoMsg );
				self.renderItems( res.data.task );
				self.refreshList();
			} ).fail( function() {
				Toast.error( netErrText() );
			} );
		},

		dryRunLoop: function() {
			var self = this;
			if ( ! self.currentTaskId ) {
				Toast.error( i18n.noTask || '请先创建或选择一个任务' );
				return;
			}
			var $btn = $( '#wpmind-workflow-alt-dryrun, #wpmind-media-workflow-dryrun' );
			$btn.prop( 'disabled', true );
			$( '#wpmind-workflow-status' ).text( i18n.dryRunning || '…' );

			function round() {
				$.post( wpmindData.ajaxurl, {
					action: 'wpmind_workflow_alt_dry_run',
					nonce: wpmindData.nonce,
					task_id: self.currentTaskId
				} ).done( function( res ) {
					if ( ! res.success ) {
						Toast.error( errText( res ) );
						$btn.prop( 'disabled', false );
						return;
					}
					self.renderItems( res.data.task );
					self.refreshList();
					if ( res.data.done ) {
						var doneMsg = i18n.done || '预演完成';
						Toast.success( doneMsg );
						$( '#wpmind-workflow-status' ).text( doneMsg );
						self.setActionButtons( res.data.task );
						$btn.prop( 'disabled', false );
					} else {
						round();
					}
				} ).fail( function() {
					Toast.error( netErrText() );
					$btn.prop( 'disabled', false );
				} );
			}
			round();
		},

		submitReview: function() {
			var self = this;
			if ( ! self.currentTaskId ) {
				return;
			}
			$( '#wpmind-workflow-status' ).text( i18n.submitting || '…' );
			$.post( wpmindData.ajaxurl, {
				action: 'wpmind_workflow_alt_submit_review',
				nonce: wpmindData.nonce,
				task_id: self.currentTaskId
			} ).done( function( res ) {
				if ( ! res.success ) {
					Toast.error( errText( res ) );
					return;
				}
				self.renderItems( res.data.task );
				self.refreshList();
				var reviewMsg = i18n.submittedReview || '已提交审核';
				Toast.success( reviewMsg );
				$( '#wpmind-workflow-status' ).text( reviewMsg );
			} ).fail( function() {
				Toast.error( netErrText() );
			} );
		},

		reviewOne: function( objectId, decision ) {
			var self = this;
			if ( ! self.currentTaskId || ! objectId ) {
				return;
			}
			var type = ( self.currentTask && self.currentTask.type ) || '';
			var action = type === 'meta_bulk' ? 'wpmind_workflow_meta_review' : 'wpmind_workflow_alt_review';
			$( '#wpmind-workflow-status' ).text( i18n.reviewing || '…' );
			$.post( wpmindData.ajaxurl, {
				action: action,
				nonce: wpmindData.nonce,
				task_id: self.currentTaskId,
				decisions: JSON.stringify( [ { object_id: objectId, decision: decision } ] )
			} ).done( function( res ) {
				if ( ! res.success ) {
					Toast.error( errText( res ) );
					return;
				}
				var msg = decision === 'approve' ? ( i18n.approved || '已批准' ) : ( i18n.rejected || '已驳回' );
				Toast.success( msg );
				$( '#wpmind-workflow-status' ).text( msg );
				self.renderItems( res.data.task );
				self.refreshList();
			} ).fail( function() {
				Toast.error( netErrText() );
			} );
		},

		reviewAll: function( decision ) {
			var self = this;
			if ( ! self.currentTaskId || ! self.currentTask ) {
				Toast.error( i18n.noTask || '请先创建或选择一个任务' );
				return;
			}
			var decisions = [];
			( self.currentTask.items || [] ).forEach( function( it ) {
				var st = it.item_status || '';
				if ( decision === 'approve' && st === 'previewed' ) {
					decisions.push( { object_id: it.object_id, decision: 'approve' } );
				} else if ( decision === 'reject' && ( st === 'previewed' || st === 'approved' ) ) {
					decisions.push( { object_id: it.object_id, decision: 'reject' } );
				}
			} );
			if ( ! decisions.length ) {
				Toast.info( i18n.noReviewableItems || '当前没有可审核的项目' );
				return;
			}
			var type = self.currentTask.type || '';
			var action = type === 'meta_bulk' ? 'wpmind_workflow_meta_review' : 'wpmind_workflow_alt_review';
			var $btns = $( '#wpmind-workflow-approve-all, #wpmind-workflow-reject-all' );
			$btns.prop( 'disabled', true );
			$( '#wpmind-workflow-status' ).text( i18n.reviewing || '…' );
			$.post( wpmindData.ajaxurl, {
				action: action,
				nonce: wpmindData.nonce,
				task_id: self.currentTaskId,
				decisions: JSON.stringify( decisions )
			} ).done( function( res ) {
				if ( ! res.success ) {
					Toast.error( errText( res ) );
					self.renderItems( self.currentTask );
					return;
				}
				var msg = decision === 'approve'
					? ( i18n.bulkApproveDone || '已批量批准当前待审核项' )
					: ( i18n.bulkRejectDone || '已批量驳回当前审核项' );
				Toast.success( msg );
				$( '#wpmind-workflow-status' ).text( msg );
				self.renderItems( res.data.task );
				self.refreshList();
			} ).fail( function() {
				Toast.error( netErrText() );
				self.renderItems( self.currentTask );
			} );
		},

		applyLoop: function() {
			var self = this;
			if ( ! self.currentTaskId ) {
				return;
			}
			var $btn = $( '#wpmind-workflow-alt-apply' );
			$btn.prop( 'disabled', true );
			$( '#wpmind-workflow-status' ).text( i18n.applying || '…' );

			function round() {
				$.post( wpmindData.ajaxurl, {
					action: 'wpmind_workflow_alt_apply',
					nonce: wpmindData.nonce,
					task_id: self.currentTaskId
				} ).done( function( res ) {
					if ( ! res.success ) {
						Toast.error( errText( res ) );
						$btn.prop( 'disabled', false );
						return;
					}
					self.renderItems( res.data.task );
					self.refreshList();
					if ( res.data.done ) {
						var applyMsg = i18n.applyDone || '写入完成';
						Toast.success( applyMsg );
						$( '#wpmind-workflow-status' ).text( applyMsg );
						self.setActionButtons( res.data.task );
					} else {
						round();
					}
				} ).fail( function() {
					Toast.error( netErrText() );
					$btn.prop( 'disabled', false );
				} );
			}
			round();
		},

		undoApplied: function() {
			var self = this;
			if ( ! self.currentTaskId ) {
				return;
			}
			$( '#wpmind-workflow-status' ).text( i18n.undoing || '…' );
			$.post( wpmindData.ajaxurl, {
				action: 'wpmind_workflow_alt_undo',
				nonce: wpmindData.nonce,
				task_id: self.currentTaskId
			} ).done( function( res ) {
				if ( ! res.success ) {
					Toast.error( errText( res ) );
					return;
				}
				var undoMsg = i18n.undoDone || '已撤销写入';
				Toast.success( undoMsg );
				$( '#wpmind-workflow-status' ).text( undoMsg );
				self.renderItems( res.data.task );
				self.refreshList();
			} ).fail( function() {
				Toast.error( netErrText() );
			} );
		},

		loadTask: function( id ) {
			var self = this;
			if ( ! id ) {
				return;
			}
			self.currentTaskId = id;
			$.get( wpmindData.ajaxurl, {
				action: 'wpmind_workflow_task_get',
				nonce: wpmindData.nonce,
				task_id: id
			} ).done( function( res ) {
				if ( res.success ) {
					self.renderItems( res.data.task );
				}
			} );
		},

		refreshList: function() {
			$.get( wpmindData.ajaxurl, {
				action: 'wpmind_workflow_task_list',
				nonce: wpmindData.nonce,
				limit: 20
			} ).done( function( res ) {
				if ( ! res.success ) {
					return;
				}
				var $tb = $( '#wpmind-workflow-task-table tbody' );
				$tb.empty();
				if ( ! res.data.tasks.length ) {
					$tb.append( '<tr class="wpmind-workflow-none"><td colspan="6">当前没有任务</td></tr>' );
					return;
				}
				res.data.tasks.forEach( function( t ) {
					$tb.append(
						'<tr data-task-id="' + t.id + '">' +
						'<td class="num">' + t.id + '</td>' +
						'<td>' + esc( taskTypeLabel( t.type ) ) + '</td>' +
						'<td>' + taskPill( t.status ) + '</td>' +
						'<td>' + esc( progressText( t ) ) + '</td>' +
						'<td class="mono">' + esc( t.created_at_local || t.created_at || '' ) + '</td>' +
						'<td><span class="wenpai-actions"><button type="button" class="btn btn-sm btn-secondary wpmind-workflow-view" data-task-id="' + t.id + '">查看</button></span></td>' +
						'</tr>'
					);
				} );
			} );
		},

		renderItems: function( task ) {
			if ( ! task ) {
				return;
			}
			this.currentTaskId = task.id;
			this.currentTask = task;
			this.setActionButtons( task );
			var $wrap = $( '#wpmind-workflow-items' );
			var $body = $( '#wpmind-workflow-items-body' );
			$body.empty();
			var taskType = task.type || '';
			var approvable = 0;
			var rejectable = 0;
			( task.items || [] ).forEach( function( it ) {
				var st = it.item_status || '';
				var actions = '';
				if ( ( taskType === 'alt_bulk' || taskType === 'meta_bulk' ) && ( st === 'previewed' || st === 'approved' ) ) {
					if ( st === 'previewed' ) {
						approvable++;
					}
					rejectable++;
					actions =
						'<span class="wenpai-actions">' +
						'<button type="button" class="btn btn-sm btn-secondary wpmind-workflow-approve" data-object-id="' + it.object_id + '">批准</button>' +
						'<button type="button" class="btn btn-sm btn-ghost wpmind-workflow-reject" data-object-id="' + it.object_id + '">驳回</button>' +
						'</span>';
				}
				$body.append(
					'<tr>' +
					'<td class="num">' + it.object_id + '</td>' +
					'<td class="mono">' + esc( snapshotFmt( it.before ) ) + '</td>' +
					'<td class="mono">' + esc( snapshotFmt( it.proposed ) ) + '</td>' +
					'<td class="mono">' + esc( snapshotFmt( it.applied ) ) + '</td>' +
					'<td>' + itemPill( st, it.error_message ) + '</td>' +
					'<td>' + actions + '</td>' +
					'</tr>'
				);
			} );
			$( '#wpmind-workflow-approve-all' ).prop( 'disabled', approvable === 0 );
			$( '#wpmind-workflow-reject-all' ).prop( 'disabled', rejectable === 0 );
			$wrap.prop( 'hidden', false );
		}
	};

	$( function() {
		var safeInit = Admin.safeInit || function( label, fn ) {
			try { fn(); } catch ( e ) { if ( window.console ) { console.error( label, e ); } }
		};
		safeInit( 'workflow', function() {
			Workflow.init();
		} );
	} );
}( jQuery ) );
