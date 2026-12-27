/**
 * WPMind Admin GEO settings handlers.
 *
 * @package WPMind
 * @since 3.10.0
 */

( function( $ ) {
	'use strict';

	var Admin = window.WPMindAdmin || ( window.WPMindAdmin = {} );
	var Toast = Admin.Toast || {
		success: function() {},
		error: function() {},
		warning: function() {},
		info: function() {}
	};

	/**
	 * GEO Settings Manager
	 */
	var GeoManager = {
		init: function() {
			this.initSectionTabs();
			this.bindEvents();
		},

		parseSectionFromHref: function( href ) {
			try {
				var parsed = new URL( href, window.location.href );
				return parsed.searchParams.get( 'section' ) || 'basics';
			} catch ( err ) {
				var m = String( href || '' ).match( /[?&]section=([^&#]+)/ );
				return m ? decodeURIComponent( m[ 1 ] ) : 'basics';
			}
		},

		initSectionTabs: function() {
			var self = this;
			var $links = $( '.wpmind-geo-panel .wpmind-geo-subnav a' );
			if ( ! $links.length ) {
				return;
			}
			$links.each( function() {
				var $link = $( this );
				var sec = self.parseSectionFromHref( $link.attr( 'href' ) || '' );
				$link.attr( 'data-geo-section', sec );
				$link.attr( 'aria-controls', 'wpmind-geo-section-' + sec );
			} );
			$links.on( 'click', function( e ) {
				if ( e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || ( e.which && e.which > 1 ) ) {
					return;
				}
				e.preventDefault();
				var $link = $( this );
				var sec = $link.attr( 'data-geo-section' ) || self.parseSectionFromHref( $link.attr( 'href' ) || '' );
				self.switchSection( sec, $link.attr( 'href' ) || '' );
			} );
		},

		switchSection: function( section, href ) {
			var $panel = $( '.wpmind-geo-panel' );
			$panel.find( '.wpmind-geo-subnav a' ).each( function() {
				var $a = $( this );
				var active = $a.attr( 'data-geo-section' ) === section;
				$a.toggleClass( 'on', active );
				if ( active ) {
					$a.attr( 'aria-current', 'page' );
				} else {
					$a.removeAttr( 'aria-current' );
				}
			} );

			$panel.children( '[data-wenpai-group]' ).each( function() {
				var el = this;
				var match = el.getAttribute( 'data-wenpai-group' ) === section;
				el.hidden = ! match;
				if ( match ) {
					el.removeAttribute( 'data-wenpai-view-hidden' );
				} else {
					el.setAttribute( 'data-wenpai-view-hidden', '' );
				}
			} );

			$panel.find( '[data-geo-guide]' ).each( function() {
				this.hidden = this.getAttribute( 'data-geo-guide' ) !== section;
			} );

			if ( href && window.history && 'function' === typeof window.history.replaceState ) {
				window.history.replaceState( null, '', href );
			}
		},

		bindEvents: function() {
			var self = this;
			$( '#wpmind-save-geo' ).on( 'click', function() {
				self.saveSettings();
			} );
		},

		saveSettings: function() {
			var $button = $( '#wpmind-save-geo' );

			var settings = {
				// Basics.
				wpmind_geo_enabled: $( 'input[name="wpmind_geo_enabled"]' ).is( ':checked' ) ? 1 : 0,
				wpmind_chinese_optimize: $( 'input[name="wpmind_chinese_optimize"]' ).is( ':checked' ) ? 1 : 0,
				wpmind_geo_signals: $( 'input[name="wpmind_geo_signals"]' ).is( ':checked' ) ? 1 : 0,
				wpmind_crawler_tracking: $( 'input[name="wpmind_crawler_tracking"]' ).is( ':checked' ) ? 1 : 0,

				// Content.
				wpmind_standalone_markdown_feed: $( 'input[name="wpmind_standalone_markdown_feed"]' ).is( ':checked' ) ? 1 : 0,
				wpmind_llms_txt_enabled: $( 'input[name="wpmind_llms_txt_enabled"]' ).is( ':checked' ) ? 1 : 0,
				wpmind_ai_sitemap_enabled: $( 'input[name="wpmind_ai_sitemap_enabled"]' ).is( ':checked' ) ? 1 : 0,
				wpmind_ai_sitemap_max_entries: $( 'input[name="wpmind_ai_sitemap_max_entries"]' ).val() || 500,
				wpmind_ai_summary_enabled: $( 'input[name="wpmind_ai_summary_enabled"]' ).is( ':checked' ) ? 1 : 0,
				wpmind_ai_summary_fallback: $( 'select[name="wpmind_ai_summary_fallback"]' ).val() || 'excerpt',

				// Schema.
				wpmind_schema_enabled: $( 'input[name="wpmind_schema_enabled"]' ).is( ':checked' ) ? 1 : 0,
				wpmind_schema_mode: $( 'select[name="wpmind_schema_mode"]' ).val() || 'auto',
				wpmind_entity_linker_enabled: $( 'input[name="wpmind_entity_linker_enabled"]' ).is( ':checked' ) ? 1 : 0,

				// Brand entity.
				wpmind_brand_entity_enabled: $( 'input[name="wpmind_brand_entity_enabled"]' ).is( ':checked' ) ? 1 : 0,
				wpmind_brand_org_type: $( 'select[name="wpmind_brand_org_type"]' ).val() || 'Organization',
				wpmind_brand_name: $( 'input[name="wpmind_brand_name"]' ).val() || '',
				wpmind_brand_description: $( 'textarea[name="wpmind_brand_description"]' ).val() || '',
				wpmind_brand_url: $( 'input[name="wpmind_brand_url"]' ).val() || '',
				wpmind_brand_founding_date: $( 'input[name="wpmind_brand_founding_date"]' ).val() || '',
				wpmind_brand_social_facebook: $( 'input[name="wpmind_brand_social_facebook"]' ).val() || '',
				wpmind_brand_social_twitter: $( 'input[name="wpmind_brand_social_twitter"]' ).val() || '',
				wpmind_brand_social_linkedin: $( 'input[name="wpmind_brand_social_linkedin"]' ).val() || '',
				wpmind_brand_social_youtube: $( 'input[name="wpmind_brand_social_youtube"]' ).val() || '',
				wpmind_brand_social_github: $( 'input[name="wpmind_brand_social_github"]' ).val() || '',
				wpmind_brand_social_weibo: $( 'input[name="wpmind_brand_social_weibo"]' ).val() || '',
				wpmind_brand_social_zhihu: $( 'input[name="wpmind_brand_social_zhihu"]' ).val() || '',
				wpmind_brand_social_wechat: $( 'input[name="wpmind_brand_social_wechat"]' ).val() || '',
				wpmind_brand_wikidata_url: $( 'input[name="wpmind_brand_wikidata_url"]' ).val() || '',
				wpmind_brand_wikipedia_url: $( 'input[name="wpmind_brand_wikipedia_url"]' ).val() || '',
				wpmind_brand_contact_email: $( 'input[name="wpmind_brand_contact_email"]' ).val() || '',
				wpmind_brand_contact_phone: $( 'input[name="wpmind_brand_contact_phone"]' ).val() || '',

				// Control.
				wpmind_ai_indexing_enabled: $( 'input[name="wpmind_ai_indexing_enabled"]' ).is( ':checked' ) ? 1 : 0,
				wpmind_ai_default_declaration: $( 'select[name="wpmind_ai_default_declaration"]' ).val() || 'original',
				wpmind_ai_excluded_post_types: [],
				wpmind_robots_ai_enabled: $( 'input[name="wpmind_robots_ai_enabled"]' ).is( ':checked' ) ? 1 : 0,
				wpmind_robots_ai_rules: {}
			};

			$( 'input[name="wpmind_ai_excluded_post_types[]"]:checked' ).each( function() {
				settings.wpmind_ai_excluded_post_types.push( $( this ).val() );
			} );

			$( 'select[name^="wpmind_robots_ai_rules["]' ).each( function() {
				var name = $( this ).attr( 'name' );
				var match = name.match( /\[(.+?)\]/ );
				if ( match ) {
					settings.wpmind_robots_ai_rules[ match[ 1 ] ] = $( this ).val();
				}
			} );

			if ( 'undefined' === typeof wpmindData ) {
				Toast.error( '配置错误，请刷新页面后重试' );
				return;
			}

			var geoOriginalHtml = $button.html();
			$button.addClass( 'is-busy' ).text( '保存中…' ).prop( 'disabled', true );

			$.ajax( {
				url: wpmindData.ajaxurl,
				type: 'POST',
				data: {
					action: 'wpmind_save_geo_settings',
					nonce: wpmindData.nonce,
					settings: settings
				},
				success: function( response ) {
					if ( response.success ) {
						$button.removeClass( 'is-busy' ).text( '已保存' );
						Toast.success( 'GEO 设置已保存' );
						setTimeout( function() {
							$button.html( geoOriginalHtml ).prop( 'disabled', false );
						}, 1200 );
					} else {
						$button.removeClass( 'is-busy' ).text( '保存失败' );
						Toast.error( ( response.data && response.data.message ) || '保存失败' );
						setTimeout( function() {
							$button.html( geoOriginalHtml ).prop( 'disabled', false );
						}, 1800 );
					}
				},
				error: function() {
					$button.removeClass( 'is-busy' ).text( '网络错误' );
					Toast.error( '网络错误' );
					setTimeout( function() {
						$button.html( geoOriginalHtml ).prop( 'disabled', false );
					}, 1800 );
				}
			} );
		}
	};

	Admin.GeoManager = GeoManager;

	$( function() {
		if ( ! $( '#wpmind-save-geo' ).length ) {
			return;
		}

		var safeInit = Admin.safeInit || function( label, fn ) {
			try {
				fn();
			} catch ( error ) {
				console.warn( '[WPMind] ' + label + ' init failed:', error );
			}
		};

		safeInit( 'geo', function() {
			GeoManager.init();
		} );
	} );
} )( jQuery );
