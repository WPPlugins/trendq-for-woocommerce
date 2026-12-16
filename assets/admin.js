/**
 * TrendQ native WooCommerce admin.
 *
 * All application code is packaged with the plugin. Data travels through the
 * same-origin, nonce-protected WordPress gateway; no merchant token or
 * WooCommerce REST credential is exposed to this script.
 */
( function () {
	'use strict';

	var config = window.TrendQAdmin || {};
	var root   = document.getElementById( 'trendq-native-app' );

	function append( parent, children ) {
		( children || [] ).forEach(
			function ( child ) {
				if ( child === null || typeof child === 'undefined' ) {
					return;
				}
				parent.appendChild(
					typeof child === 'string'
						? document.createTextNode( child )
						: child
				);
			}
		);
		return parent;
	}

	/** Create DOM nodes without interpreting service-provided strings as HTML. */
	function el( tag, attributes, children ) {
		var node = document.createElement( tag );
		Object.keys( attributes || {} ).forEach(
			function ( key ) {
				var value = attributes[ key ];
				if ( value === null || typeof value === 'undefined' || value === false ) {
					return;
				}
				if ( key === 'className' ) {
					node.className = value;
				} else if ( key === 'text' ) {
					node.textContent = value;
				} else if ( key === 'checked' ) {
					node.checked = Boolean( value );
				} else if ( key === 'disabled' ) {
					node.disabled = Boolean( value );
				} else if ( key === 'value' ) {
					node.value = value;
				} else {
					node.setAttribute( key, String( value ) );
				}
			}
		);
		return append( node, children );
	}

	function api( merchantAction, payload ) {
		var body = new FormData();
		body.append( 'action', 'trendq_native_api' );
		body.append( 'nonce', config.nonce || '' );
		body.append( 'merchant_action', merchantAction );
		body.append( 'payload', JSON.stringify( payload || {} ) );

		return fetch(
			config.ajaxUrl,
			{
				method: 'POST',
				credentials: 'same-origin',
				body: body,
			}
		).then(
			function ( response ) {
				return response.json().catch(
					function () {
						throw new Error( 'TrendQ returned an invalid response.' );
					}
				).then(
					function ( json ) {
						if ( ! response.ok || ! json || ! json.success ) {
							var message = json && json.data && json.data.message
								? json.data.message
								: 'TrendQ could not complete this request.';
							throw new Error( message );
						}
						return json.data;
					}
				);
			}
		);
	}

	/** Return only an exact Stripe-hosted Checkout or Billing Portal URL. */
	function safeStripeBillingUrl( value, action ) {
		var expectedHosts = {
			stripe_create_checkout: 'checkout.stripe.com',
			stripe_create_portal: 'billing.stripe.com',
		};
		var expected      = expectedHosts[ action ];
		if ( ! expected || typeof value !== 'string' ) {
			throw new Error( 'TrendQ returned an invalid Stripe billing link.' );
		}
		var target = new URL( value );
		if (
			target.protocol !== 'https:' ||
			target.hostname.toLowerCase() !== expected ||
			target.username || target.password || target.port
		) {
			throw new Error( 'TrendQ returned a billing link outside Stripe.' );
		}
		return target.href;
	}

	/** Return a signed export URL only on the configured Supabase origin/bucket. */
	function safePrivacyDownloadUrl( value ) {
		if ( typeof value !== 'string' || ! config.apiOrigin ) {
			throw new Error( 'TrendQ returned an invalid privacy export link.' );
		}
		var target = new URL( value );
		if (
			target.protocol !== 'https:' ||
			target.origin !== config.apiOrigin ||
			target.username || target.password || target.port ||
			target.pathname.indexOf( '/storage/v1/object/sign/merchant-privacy-exports/' ) !== 0
		) {
			throw new Error( 'TrendQ returned an invalid privacy export link.' );
		}
		return target.href;
	}

	function clearRoot() {
		while ( root && root.firstChild ) {
			root.removeChild( root.firstChild );
		}
	}

	function loading( message ) {
		if ( ! root ) {
			return;
		}
		clearRoot();
		append(
			root,
			[
				el(
					'div',
					{ className: 'trendq-loading', role: 'status' },
					[
						el( 'span', { className: 'spinner is-active', 'aria-hidden': 'true' } ),
						message || 'Loading TrendQ…',
					]
				),
			]
		);
	}

	function humanize( value ) {
		return String( value || 'Not available' ).replace( /_/g, ' ' );
	}

	function number( value ) {
		var parsed = Number( value );
		return Number.isFinite( parsed ) ? parsed.toLocaleString() : '—';
	}

	function percent( value ) {
		var parsed = Number( value );
		if ( ! Number.isFinite( parsed ) ) {
			return '—';
		}
		return Math.round( parsed <= 1 ? parsed * 100 : parsed ) + '%';
	}

	function date( value ) {
		if ( ! value ) {
			return 'Not yet';
		}
		var parsed = new Date( value );
		return Number.isNaN( parsed.getTime() ) ? String( value ) : parsed.toLocaleString();
	}

	function pageUrl( page, parameters ) {
		var base = config.pages && config.pages[ page ];
		if ( ! base ) {
			return '#';
		}
		var target = new URL( base, window.location.origin );
		Object.keys( parameters || {} ).forEach(
			function ( key ) {
				target.searchParams.set( key, parameters[ key ] );
			}
		);
		return target.pathname + target.search;
	}

	function linkButton( label, page, primary, parameters ) {
		return el(
			'a',
			{
				className: primary ? 'button button-primary' : 'button',
				href: pageUrl( page, parameters ),
				text: label,
			}
		);
	}

	function badge( label, tone ) {
		return el( 'span', { className: 'trendq-status trendq-status--' + ( tone || 'neutral' ), text: label } );
	}

	function panel( title, description, children, className ) {
		var content = [ el( 'h2', { text: title } ) ];
		if ( description ) {
			content.push( el( 'p', { className: 'description', text: description } ) );
		}
		return el( 'section', { className: 'trendq-panel ' + ( className || '' ) }, content.concat( children || [] ) );
	}

	function metric( label, value, detail ) {
		var detailNode = null;
		if ( detail ) {
			detailNode = el( 'small', { text: detail } );
		}
		return el(
			'div',
			{ className: 'trendq-metric' },
			[
				el( 'strong', { text: value } ),
				el( 'span', { text: label } ),
				detailNode,
			]
		);
	}

	function notice( title, message, tone, action ) {
		return el(
			'div',
			{ className: 'notice inline notice-' + ( tone || 'info' ), role: 'status' },
			[
				el( 'h2', { text: title } ),
				el( 'p', { text: message } ),
				action || null,
			]
		);
	}

	function renderError( error ) {
		if ( ! root ) {
			return;
		}
		clearRoot();
		var retry = el( 'button', { className: 'button button-primary', type: 'button', text: 'Retry' } );
		retry.addEventListener( 'click', loadCurrentView );
		root.appendChild(
			notice(
				'TrendQ could not load this page',
				error && error.message ? error.message : String( error ),
				'error',
				retry
			)
		);
	}

	function paidFeaturesReady( billing ) {
		return Boolean(
			billing &&
			billing.status === 'active' &&
			billing.plan !== 'free' &&
			billing.plan_covers_catalog !== false
		);
	}

	function paidGate( billing ) {
		var required = billing && ( billing.required_plan_label || billing.required_plan );
		return notice(
			'Activate the catalog plan to continue',
			( required ? required + ' is required for this catalog. ' : '' ) +
				'Start the free trial or manage your TrendQ subscription through Stripe.',
			'warning',
			linkButton( 'View plans', 'plans', true )
		);
	}

	function loadHome() {
		loading( 'Loading store overview…' );
		Promise.all( [ api( 'get_store' ), api( 'get_billing' ) ] ).then(
			function ( values ) {
				var store   = values[ 0 ].store || {};
				var billing = values[ 1 ].billing || {};
				clearRoot();

				root.appendChild(
					panel(
						store.store_name || 'Connected WooCommerce store',
						store.shop_domain || '',
						[
							el(
								'div',
								{ className: 'trendq-summary-row' },
								[
									badge( humanize( store.sync_status ), store.sync_status === 'completed' ? 'connected' : 'neutral' ),
									el( 'span', { text: 'Last sync: ' + date( store.last_synced_at ) } ),
									el( 'span', { text: 'Plan: ' + ( billing.plan_name || humanize( billing.plan ) ) } ),
								]
							),
						]
					)
				);

				if ( ! paidFeaturesReady( billing ) ) {
					root.appendChild( paidGate( billing ) );
					root.appendChild(
						panel(
							'Next step',
							'Sync and connection controls remain available before plan activation.',
							[
								linkButton( 'Open Settings', 'settings', true ),
								linkButton( 'Check Connection', 'connection', false ),
							]
						)
					);
					return;
				}

				return Promise.all(
					[
						api( 'get_dashboard' ),
						api( 'get_recommendations', { open_only: true, preview_only: true, limit: 5 } ),
					]
				).then(
					function ( data ) {
						var dashboard = data[ 0 ] || {};
						var recs      = data[ 1 ].recommendations || [];
						root.appendChild(
							el(
								'div',
								{ className: 'trendq-metrics' },
								[
									metric( 'Open decisions', number( dashboard.total_open_recommendations ), 'Current published week' ),
									metric( 'Ready for review', number( dashboard.total_review_recommendations ), 'Merchant decisions' ),
									metric( 'Trend match', percent( dashboard.trend_match_score ), 'Catalog alignment' ),
									metric( 'Preview items', number( recs.length ), 'Highest-priority items' ),
								]
							)
						);

						var latest = dashboard.latest_report;
						root.appendChild(
							panel(
								latest && latest.title ? latest.title : 'Weekly merchandising plan',
								latest
									? 'Week ' + latest.report_week_start + ' – ' + latest.report_week_end
									: 'The first plan will appear after catalog sync and plan activation.',
								[
									latest ? badge( humanize( latest.status ), 'connected' ) : null,
									linkButton( 'Open plan', 'plan', true ),
									linkButton( 'Explore trends', 'trends', false ),
								]
							)
						);
					}
				);
			}
		).catch( renderError );
	}

	function recommendationCard( recommendation, readOnly ) {
		var status         = humanize( recommendation.status );
		var actions        = el( 'div', { className: 'trendq-actions' } );
		var statusTone     = recommendation.status === 'actioned' ? 'connected' : 'neutral';
		var priorityNode   = null;
		var suggestionNode = null;
		var impactNode     = null;
		if ( recommendation.priority ) {
			priorityNode = el( 'span', { text: 'Priority: ' + humanize( recommendation.priority ) } );
		}
		if ( recommendation.suggested_action ) {
			suggestionNode = el( 'p', { className: 'trendq-callout', text: recommendation.suggested_action } );
		}
		if ( recommendation.expected_impact ) {
			impactNode = el( 'p', { className: 'description', text: 'Expected impact: ' + recommendation.expected_impact } );
		}
		var card = panel(
			recommendation.title || 'Merchandising decision',
			recommendation.rationale || '',
			[
				el(
					'div',
					{ className: 'trendq-summary-row' },
					[
						badge( humanize( recommendation.type ), 'neutral' ),
						badge( status, statusTone ),
						priorityNode,
					]
				),
				suggestionNode,
				impactNode,
				readOnly ? null : actions,
			],
			'trendq-recommendation'
		);

		if ( ! readOnly && recommendation.status !== 'actioned' && recommendation.status !== 'dismissed' ) {
			var save = el( 'button', { className: 'button', type: 'button', text: recommendation.status === 'saved' ? 'Saved' : 'Save for later' } );
			var done = el( 'button', { className: 'button button-primary', type: 'button', text: 'Mark done' } );
			if ( recommendation.status === 'saved' ) {
				save.disabled = true;
			}

			function update( status, button ) {
				button.disabled = true;
				api(
					'update_recommendation_status',
					{ recommendation_id: recommendation.id, status: status }
				).then( loadPlan ).catch(
					function ( error ) {
						button.disabled = false;
						window.alert( error.message );
					}
				);
			}
			save.addEventListener(
				'click',
				function () {
					update( 'saved', save );
				}
			);
			done.addEventListener(
				'click',
				function () {
					update( 'actioned', done );
				}
			);
			append( actions, [ save, done ] );
		}
		return card;
	}

	function loadPlan() {
		loading( 'Loading this week’s plan…' );
		api( 'get_billing' ).then(
			function ( billingData ) {
				var billing = billingData.billing || {};
				if ( ! paidFeaturesReady( billing ) ) {
					clearRoot();
					root.appendChild( paidGate( billing ) );
					return null;
				}
				return api( 'get_recommendations', { limit: 50 } );
			}
		).then(
			function ( data ) {
				if ( ! data ) {
					return;
				}
				clearRoot();
				var recommendations = data.recommendations || [];
				root.appendChild(
					panel(
						'This week’s decisions',
						data.report_week_start ? 'Published week starting ' + data.report_week_start : 'Current published plan',
						[
							badge( number( recommendations.length ) + ' items', 'neutral' ),
						]
					)
				);
				if ( ! recommendations.length ) {
					root.appendChild( notice( 'No open decisions', 'TrendQ analyzed the current report but found no recommendation that cleared its evidence safeguards.', 'info' ) );
					return;
				}
				recommendations.forEach(
					function ( item ) {
						root.appendChild( recommendationCard( item, false ) );
					}
				);
			}
		).catch( renderError );
	}

	function productEditLink( match ) {
		var id = match && Number( match.external_product_id );
		if ( ! Number.isInteger( id ) || id <= 0 || ! config.editProductUrl ) {
			return null;
		}
		var target = new URL( config.editProductUrl, window.location.origin );
		target.searchParams.set( 'post', String( id ) );
		target.searchParams.set( 'action', 'edit' );
		return el( 'a', { className: 'button', href: target.pathname + target.search, text: 'Open product in WooCommerce' } );
	}

	function loadTrends() {
		loading( 'Loading trend evidence…' );
		api( 'get_billing' ).then(
			function ( billingData ) {
				var billing = billingData.billing || {};
				if ( ! paidFeaturesReady( billing ) ) {
					clearRoot();
					root.appendChild( paidGate( billing ) );
					return null;
				}
				return api( 'get_trends', { limit: 25 } );
			}
		).then(
			function ( data ) {
				if ( ! data ) {
					return;
				}
				clearRoot();
				var trends  = data.trends || data.attribute_movers || [];
				var summary = data.store_sales_summary || {};
				root.appendChild(
					el(
						'div',
						{ className: 'trendq-metrics' },
						[
							metric( 'Signals', number( trends.length ), humanize( data.audience_scope ) ),
							metric( 'Net units', number( summary.total_net_units ), 'Store demand evidence' ),
							metric( 'Products with sales', number( summary.products_with_sales ), 'Observed products' ),
							metric( 'Taxonomy coverage', percent( summary.taxonomy_coverage ), 'Catalog classified' ),
						]
					)
				);
				if ( ! trends.length ) {
					root.appendChild( notice( 'No trend evidence yet', 'Complete catalog sync and wait for the current evidence window.', 'info' ) );
					return;
				}
				trends.forEach(
					function ( trend ) {
						var trendTone    = trend.trend_direction === 'rising' ? 'connected' : 'neutral';
						var categoryNode = null;
						var shareNode    = null;
						var topMatchNode = null;
						if ( trend.category ) {
							categoryNode = el( 'span', { text: trend.category } );
						}
						if ( trend.share_delta_pp !== null && typeof trend.share_delta_pp !== 'undefined' ) {
							shareNode = el( 'span', { text: Number( trend.share_delta_pp ).toFixed( 1 ) + ' pp share change' } );
						}
						if ( trend.top_match ) {
							topMatchNode = el( 'p', { text: 'Best catalog match: ' + ( trend.top_match.title || 'Product' ) } );
						}
						root.appendChild(
							panel(
								trend.trend_name || 'Market signal',
								trend.reason || trend.market_verdict || '',
								[
									el(
										'div',
										{ className: 'trendq-summary-row' },
										[
										badge( humanize( trend.trend_direction ), trendTone ),
										categoryNode,
										shareNode,
										]
									),
								topMatchNode,
									productEditLink( trend.top_match ),
								]
							)
						);
					}
				);
			}
		).catch( renderError );
	}

	function loadHistory() {
		loading( 'Loading weekly plan history…' );
		api( 'get_billing' ).then(
			function ( billingData ) {
				var billing = billingData.billing || {};
				if ( ! paidFeaturesReady( billing ) ) {
					clearRoot();
					root.appendChild( paidGate( billing ) );
					return null;
				}
				var reportId = new URLSearchParams( window.location.search ).get( 'report_id' );
				if ( reportId ) {
					return api( 'get_report', { report_id: reportId } ).then(
						function ( data ) {
							return { detail: true, data: data };
						}
					);
				}
				return api( 'get_reports' ).then(
					function ( data ) {
						return { detail: false, data: data };
					}
				);
			}
		).then(
			function ( result ) {
				if ( ! result ) {
					return;
				}
				clearRoot();
				if ( result.detail ) {
					var report = result.data.report || {};
					root.appendChild(
						panel(
							report.title || 'Weekly merchandising plan',
							'Week ' + ( report.report_week_start || '—' ) + ' – ' + ( report.report_week_end || '—' ),
							[
								badge( humanize( report.status ), 'connected' ),
								el( 'p', { text: report.executive_summary || 'No executive summary.' } ),
								linkButton( 'Back to history', 'history', false ),
							]
						)
					);
					( result.data.recommendations || [] ).forEach(
						function ( recommendation ) {
							root.appendChild( recommendationCard( recommendation, true ) );
						}
					);
					return;
				}

				var reports = result.data.reports || [];
				root.appendChild(
					panel(
						'Weekly plan archive',
						'Published and archived plans remain read-only evidence for prior decisions.',
						[ badge( number( reports.length ) + ' reports', 'neutral' ) ]
					)
				);
				if ( ! reports.length ) {
					root.appendChild( notice( 'No weekly plans yet', 'The first plan publishes after the catalog is ready and billing is active.', 'info' ) );
					return;
				}
				reports.forEach(
					function ( report ) {
						root.appendChild(
							panel(
								report.title || 'Weekly merchandising plan',
								'Week ' + report.report_week_start + ' – ' + report.report_week_end + ' · Published ' + date( report.published_at || report.created_at ),
								[
									badge( humanize( report.status ), report.status === 'published' ? 'connected' : 'neutral' ),
									el( 'p', { text: report.executive_summary || 'Open this week to review the archived decisions.' } ),
									el( 'span', { className: 'trendq-count', text: number( report.recommendation_count ) + ' plan items' } ),
									linkButton( 'Open week', 'history', true, { report_id: report.id } ),
								]
							)
						);
					}
				);
			}
		).catch( renderError );
	}

	function field( label, input, description ) {
		var id              = input.id || ( 'trendq-field-' + Math.random().toString( 36 ).slice( 2 ) );
		var descriptionNode = null;
		input.id            = id;
		if ( description ) {
			descriptionNode = el( 'p', { className: 'description', text: description } );
		}
		return el(
			'div',
			{ className: 'trendq-field' },
			[
				el( 'label', { 'for': id, text: label } ),
				input,
				descriptionNode,
			]
		);
	}

	function listValue( value ) {
		return Array.isArray( value ) ? value.join( ', ' ) : '';
	}

	function splitList( value ) {
		return String( value || '' ).split( ',' ).map(
			function ( item ) {
				return item.trim();
			}
		).filter( Boolean );
	}

	function privacyPanels( exports ) {
		var exportStatus  = el( 'p', { className: 'trendq-live-status', role: 'status', 'aria-live': 'polite' } );
		var requestExport = el( 'button', { className: 'button', type: 'button', text: 'Request data export' } );
		requestExport.addEventListener(
			'click',
			function () {
				requestExport.disabled   = true;
				exportStatus.textContent = 'Queueing a store data export…';
				api( 'export_store_data' ).then(
					function () {
						exportStatus.textContent = 'Export queued. Its status will appear below.';
						window.setTimeout( loadSettings, 600 );
					}
				).catch(
					function ( error ) {
						exportStatus.textContent = error.message;
						requestExport.disabled   = false;
					}
				);
			}
		);

		var history = el( 'div', { className: 'trendq-export-history' } );
		if ( ! exports.length ) {
			history.appendChild( el( 'p', { className: 'description', text: 'No exports requested yet.' } ) );
		} else {
			exports.forEach(
				function ( item ) {
					var controls = [];
					if ( item.status === 'ready' ) {
						var download = el( 'button', { className: 'button', type: 'button', text: 'Download' } );
						download.addEventListener(
							'click',
							function () {
								download.disabled        = true;
								exportStatus.textContent = 'Preparing the signed download…';
								api( 'download_privacy_export', { export_id: item.id } ).then(
									function ( result ) {
										var target               = safePrivacyDownloadUrl( result.download_url );
										exportStatus.textContent = 'Download ready.';
										window.location.assign( target );
									}
								).catch(
									function ( error ) {
										exportStatus.textContent = error.message;
										download.disabled        = false;
									}
								);
							}
						);
						controls.push( download );
					}
					history.appendChild(
						el(
							'div',
							{ className: 'trendq-export-row' },
							[
								el( 'strong', { text: 'Store data export' } ),
								badge( humanize( item.status ), item.status === 'ready' ? 'connected' : 'neutral' ),
								el( 'span', { text: 'Requested ' + date( item.created_at ) } ),
								item.expires_at ? el( 'span', { text : 'Expires ' + date( item.expires_at ) } ) : null,
							].concat( controls )
						)
					);
				}
			);
		}

		var deleteInput  = el( 'input', { type: 'text', autocomplete: 'off', placeholder: 'Type DELETE' } );
		var deleteButton = el( 'button', { className: 'button trendq-button-danger', type: 'button', disabled: true, text: 'Delete analysis data' } );
		var deleteStatus = el( 'p', { className: 'trendq-live-status', role: 'status', 'aria-live': 'polite' } );
		deleteInput.addEventListener(
			'input',
			function () {
				deleteButton.disabled = deleteInput.value !== 'DELETE';
			}
		);
		deleteButton.addEventListener(
			'click',
			function () {
				if ( deleteInput.value !== 'DELETE' ) {
					return;
				}
				deleteInput.disabled     = true;
				deleteButton.disabled    = true;
				deleteStatus.textContent = 'Deleting TrendQ analysis data…';
				api( 'delete_analysis_data' ).then(
					function ( result ) {
						deleteStatus.textContent = result.message || 'Analysis data deleted.';
						deleteInput.value        = '';
						deleteInput.disabled     = false;
					}
				).catch(
					function ( error ) {
						deleteStatus.textContent = error.message;
						deleteInput.disabled     = false;
						deleteButton.disabled    = deleteInput.value !== 'DELETE';
					}
				);
			}
		);

		return [
			panel(
				'Privacy exports',
				'Request a portable copy of TrendQ data for this exact connected store. Exports are prepared asynchronously and expire.',
				[ requestExport, exportStatus, history ]
			),
			panel(
				'Delete TrendQ analysis data',
				'This removes TrendQ’s mirrored catalog, reports, and analysis for this store. It does not uninstall the plugin, disconnect WooCommerce, or cancel a subscription. Type DELETE to confirm.',
				[
					field( 'Confirmation', deleteInput ),
					deleteButton,
					deleteStatus,
				],
				'trendq-danger-zone'
			),
		];
	}

	function loadSettings() {
		loading( 'Loading settings and sync status…' );
		Promise.all( [ api( 'get_store' ), api( 'get_profile' ), api( 'get_sync_status' ), api( 'list_privacy_exports' ) ] ).then(
			function ( values ) {
				var store       = values[ 0 ].store || {};
				var profileData = values[ 1 ] || {};
				var profile     = profileData.profile || {};
				var sync        = values[ 2 ].store || {};
				var exports     = Array.isArray( values[ 3 ].exports ) ? values[ 3 ].exports : [];
				clearRoot();

				var syncStatus = el( 'p', { className: 'trendq-live-status', role: 'status', 'aria-live': 'polite' } );
				var syncButton = el( 'button', { className: 'button button-primary', type: 'button', text: 'Sync now' } );
				syncButton.addEventListener(
					'click',
					function () {
						syncButton.disabled    = true;
						syncStatus.textContent = 'Starting a read-only catalog sync…';
						api( 'start_scan' ).then(
							function ( result ) {
								if ( result.already_running ) {
									syncStatus.textContent = 'A sync is already in progress.';
								} else {
									syncStatus.textContent = 'Sync queued successfully.';
								}
								syncButton.disabled = false;
							}
						).catch(
							function ( error ) {
								syncStatus.textContent = error.message;
								syncButton.disabled    = false;
							}
						);
					}
				);
				root.appendChild(
					panel(
						'Data sync',
						'TrendQ reads products, inventory, and privacy-minimized order-line demand. It never writes catalog or order data.',
						[
							el(
								'div',
								{ className: 'trendq-summary-row' },
								[
									badge( humanize( sync.sync_status || store.sync_status ), sync.sync_status === 'completed' ? 'connected' : 'neutral' ),
									el( 'span', { text: 'Products mirrored: ' + number( sync.mirrored_products_count ) } ),
									el( 'span', { text: 'Orders mirrored: ' + number( sync.mirrored_orders_count ) } ),
									el( 'span', { text: 'Last sync: ' + date( sync.last_synced_at || store.last_synced_at ) } ),
								]
							),
							syncButton,
							linkButton( 'Connection', 'connection', false ),
							syncStatus,
						]
					)
				);

				var ages       = el( 'input', { type: 'text', value: listValue( store.target_age_brackets ) } );
				var lifestyles = el( 'input', { type: 'text', value: listValue( store.target_lifestyles ) } );
				var markets    = el( 'input', { type: 'text', value: listValue( store.primary_market ) } );
				var gender     = el( 'input', { type: 'text', value: store.target_gender || '' } );
				var notes      = el( 'textarea', { rows: '4', text: profile.confirmed_customer || profile.detected_customer || '' } );
				var leadTime   = el( 'input', { type: 'number', min: '1', max: '52', step: '1', value: store.lead_time_weeks || '' } );
				var incoming   = el( 'input', { type: 'checkbox', checked: store.assume_no_incoming_inventory === true } );
				var categories = [ 'top', 'bottom', 'dress', 'outerwear', 'shoe', 'bag', 'accessory' ];
				var selected   = Array.isArray( profile.main_categories ) ? profile.main_categories : [];
				var checks     = categories.map(
					function ( category ) {
						var checkbox = el( 'input', { type: 'checkbox', value: category, checked: selected.indexOf( category ) !== -1 } );
						return el( 'label', { className: 'trendq-checkbox-label' }, [ checkbox, ' ' + humanize( category ) ] );
					}
				);
				var saveStatus = el( 'p', { className: 'trendq-live-status', role: 'status', 'aria-live': 'polite' } );
				var save       = el( 'button', { className: 'button button-primary', type: 'submit', text: 'Save settings' } );
				var form       = el(
					'form',
					{ className: 'trendq-settings-form' },
					[
						field( 'Age groups', ages, 'Comma-separated audience labels.' ),
						field( 'Styles and lifestyles', lifestyles, 'Comma-separated values used to scope market evidence.' ),
						field( 'Primary markets', markets, 'Comma-separated markets or regions.' ),
						field( 'Primary customer', gender ),
						field( 'Audience notes', notes ),
						el( 'fieldset', { className: 'trendq-fieldset' }, [ el( 'legend', { text: 'Operated product categories' } ) ].concat( checks ) ),
						field( 'Supplier lead time (weeks)', leadTime, 'Whole number from 1 to 52.' ),
						el(
							'label',
							{ className: 'trendq-checkbox-label trendq-incoming-confirmation' },
							[ incoming, ' Assume there are no incoming purchase orders outside WooCommerce.' ]
						),
						el( 'p', { className: 'description', text: 'Enable this only when it is true. Otherwise TrendQ suppresses reorder quantities.' } ),
						save,
						saveStatus,
					]
				);
				form.addEventListener(
					'submit',
					function ( event ) {
						event.preventDefault();
						var chosen = checks.map(
							function ( label ) {
								return label.querySelector( 'input' );
							}
						).filter(
							function ( checkbox ) {
								return checkbox.checked;
							}
						).map(
							function ( checkbox ) {
								return checkbox.value;
							}
						);
						if ( ! chosen.length ) {
							saveStatus.textContent = 'Select at least one operated category.';
							return;
						}
						save.disabled          = true;
						saveStatus.textContent = 'Saving settings…';
						api(
							'update_settings',
							{
								target_age_brackets: splitList( ages.value ),
								target_lifestyles: splitList( lifestyles.value ),
								primary_market: splitList( markets.value ),
								target_gender: gender.value.trim(),
								confirmed_customer: notes.value.trim(),
								main_categories: chosen,
								lead_time_weeks: leadTime.value === '' ? null : Number( leadTime.value ),
								assume_no_incoming_inventory: incoming.checked,
							}
						).then(
							function () {
								saveStatus.textContent = 'Settings saved.';
								save.disabled          = false;
							}
						).catch(
							function ( error ) {
								saveStatus.textContent = error.message;
								save.disabled          = false;
							}
						);
					}
				);
				root.appendChild( panel( 'Audience and inventory planning', 'These settings personalize evidence; store identity always comes from WooCommerce.', [ form ] ) );
				privacyPanels( exports ).forEach(
					function ( privacyPanel ) {
						root.appendChild( privacyPanel );
					}
				);
			}
		).catch( renderError );
	}

	function money( amount, currency ) {
		var parsed = Number( amount );
		if ( ! Number.isFinite( parsed ) ) {
			return 'Contact us';
		}
		try {
			return new Intl.NumberFormat( 'en-US', { style: 'currency', currency: currency || 'USD', maximumFractionDigits: 0 } ).format( parsed );
		} catch ( error ) {
			return '$' + parsed;
		}
	}

	function normalizedBillingInterval( value ) {
		var normalized = String( value || '' ).toLowerCase();
		if ( normalized.indexOf( 'year' ) !== -1 || normalized.indexOf( 'annual' ) !== -1 ) {
			return 'year';
		}
		return 'month';
	}

	function loadPlans() {
		loading( 'Loading plan eligibility…' );
		api( 'get_billing' ).then(
			function ( value ) {
				var billing         = value.billing || {};
				var plans           = Array.isArray( billing.plans ) ? billing.plans : [];
				var requiredPlan    = billing.required_plan;
				var variantCount    = Number( billing.variant_count );
				var correctRail     = billing.billing_provider === 'stripe';
				var validPlan       = [ 'starter', 'growth', 'scale', 'custom' ].indexOf( requiredPlan ) !== -1;
				var controlsReady   = correctRail && validPlan && Number.isFinite( variantCount ) && variantCount > 0;
				var currentInterval = normalizedBillingInterval( billing.interval );
				var hasSubscription = correctRail && billing.plan && billing.plan !== 'free' && billing.status !== 'none' && billing.status !== 'catalog_setup';
				var trialDays       = Number.isFinite( Number( billing.trial_days ) ) ? Number( billing.trial_days ) : 14;
				clearRoot();
				root.appendChild(
					panel(
						'Catalog plan',
						'The connector plugin is free. TrendQ is a hosted subscription service with a ' + trialDays + '-day trial; pricing is based on active variants analyzed.',
						[
							el(
								'div',
								{ className: 'trendq-summary-row' },
								[
									badge( billing.status === 'active' ? 'Active' : 'Trial or subscription required', billing.status === 'active' ? 'connected' : 'neutral' ),
									el( 'span', { text: number( variantCount ) + ' active variants' } ),
									el( 'span', { text: ( billing.required_plan_label || humanize( requiredPlan ) ) + ' required' } ),
								]
							),
						]
					)
				);
				if ( ! correctRail ) {
					root.appendChild( notice( 'Billing is not ready', 'This WooCommerce store is not configured for TrendQ subscription billing yet. Contact TrendQ support if this persists.', 'error' ) );
				} else if ( ! validPlan || ! Number.isFinite( variantCount ) || variantCount < 1 ) {
					root.appendChild( notice( 'Catalog setup is still running', 'Plan selection becomes available after TrendQ counts the active variants in this store.', 'warning' ) );
				} else {
					root.appendChild( notice( 'Secure subscription billing', 'Checkout and subscription management open on Stripe. This plugin never receives or stores your card details.', 'info' ) );
				}

				var interval   = el(
					'select',
					{ disabled: ! controlsReady || hasSubscription },
					[
						el( 'option', { value: 'month', text: 'Monthly' } ),
						el( 'option', { value: 'year', text: 'Annual' } ),
					]
				);
				interval.value = currentInterval;
				root.appendChild( panel( 'Billing period', 'Annual billing includes the same workflow at the published annual price.', [ field( 'Billing period', interval ) ] ) );

				var mutationStatus = el( 'p', { className: 'trendq-live-status', role: 'status', 'aria-live': 'polite' } );
				var grid           = el( 'div', { className: 'trendq-plan-grid' } );
				plans.forEach(
					function ( plan ) {
						var isRequired = plan.slug === requiredPlan;
						var isCurrent  = plan.slug === billing.plan;
						var choose     = el( 'button', { className: isRequired ? 'button button-primary' : 'button', type : 'button', disabled : true, text : isRequired ? 'Choose required plan' : 'Not eligible for this catalog' } );
						function updateChooseState() {
							var sameContract = billing.status === 'active' && isCurrent && currentInterval === interval.value;
							choose.disabled  = ! controlsReady || ! isRequired || sameContract;
							if ( sameContract ) {
								choose.textContent = 'Current plan';
							} else if ( isRequired && hasSubscription ) {
								choose.textContent = 'Change plan in Stripe';
							} else if ( isRequired ) {
								choose.textContent = 'Start ' + trialDays + '-day trial';
							}
						}
						updateChooseState();
						interval.addEventListener( 'change', updateChooseState );
						choose.addEventListener(
							'click',
							function () {
								var action                 = hasSubscription ? 'stripe_create_portal' : 'stripe_create_checkout';
								choose.disabled            = true;
								mutationStatus.textContent = hasSubscription ? 'Opening Stripe Billing Portal…' : 'Opening secure Stripe Checkout…';
								api(
									action,
									hasSubscription ? { plan : requiredPlan } : { plan : requiredPlan, interval : interval.value }
								).then(
									function ( result ) {
										window.location.assign( safeStripeBillingUrl( result.url, action ) );
									}
								).catch(
									function ( error ) {
										mutationStatus.textContent = error.message;
										updateChooseState();
									}
								);
							}
						);
						grid.appendChild(
							panel(
								plan.label || humanize( plan.slug ),
								plan.description || '',
								[
									el( 'strong', { className: 'trendq-plan-price', text: money( plan.priceUsd, 'USD' ) + ' / month · ' + money( plan.priceAnnualUsd, 'USD' ) + ' / year' } ),
									isRequired ? badge( 'Eligible for this catalog', 'connected' ) : null,
									isCurrent ? badge( 'Current', 'neutral' ) : null,
									choose,
								],
								isRequired ? 'trendq-plan trendq-plan--required' : 'trendq-plan'
							)
						);
					}
				);
				root.appendChild( grid );
				root.appendChild( mutationStatus );

				if ( hasSubscription ) {
					var manageStatus = el( 'p', { className: 'trendq-live-status', role: 'status', 'aria-live': 'polite' } );
					var manage       = el( 'button', { className: 'button', type: 'button', disabled: ! controlsReady, text: 'Manage or cancel subscription' } );
					manage.addEventListener(
						'click',
						function () {
							manage.disabled          = true;
							manageStatus.textContent = 'Opening Stripe Billing Portal…';
							api( 'stripe_create_portal' ).then(
								function ( result ) {
									window.location.assign( safeStripeBillingUrl( result.url, 'stripe_create_portal' ) );
								}
							).catch(
								function ( error ) {
									manageStatus.textContent = error.message;
									manage.disabled          = false;
								}
							);
						}
					);
					root.appendChild(
						panel(
							'Manage subscription',
							'Update payment details, change the plan, or cancel securely in the Stripe Billing Portal. Access follows Stripe’s confirmed subscription status.',
							[ manage, manageStatus ]
						)
					);
				}
			}
		).catch( renderError );
	}

	function wireConnectionControls() {
		var confirmLinks = document.querySelectorAll( '[data-trendq-confirm]' );
		for ( var i = 0; i < confirmLinks.length; i++ ) {
			confirmLinks[ i ].addEventListener(
				'click',
				function ( event ) {
					if ( ! window.confirm( event.currentTarget.getAttribute( 'data-trendq-confirm' ) ) ) {
						event.preventDefault();
					}
				}
			);
		}

		var button = document.getElementById( 'trendq-check-connection' );
		if ( ! button ) {
			return;
		}
		button.addEventListener(
			'click',
			function () {
				var originalLabel  = button.textContent;
				var body           = new FormData();
				button.disabled    = true;
				button.textContent = 'Checking…';
				body.append( 'action', 'trendq_check_connection' );
				body.append( 'nonce', config.nonce || '' );

				fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
					.then(
						function ( response ) {
							return response.json();
						}
					)
					.then(
						function ( json ) {
							if ( json && json.success && json.data && json.data.connected ) {
								window.location.reload();
								return;
							}
							button.disabled    = false;
							button.textContent = originalLabel;
							window.alert( 'TrendQ is not connected yet. Use “Connect to TrendQ” and approve read-only access.' );
						}
					).catch(
						function () {
							button.disabled    = false;
							button.textContent = originalLabel;
						}
					);
			}
		);
	}

	function loadCurrentView() {
		if ( ! root ) {
			return;
		}
		var view    = root.getAttribute( 'data-view' ) || config.currentView || 'dashboard';
		var loaders = {
			dashboard: loadHome,
			plan: loadPlan,
			trends: loadTrends,
			history: loadHistory,
			settings: loadSettings,
			plans: loadPlans,
		};
		( loaders[ view ] || loadHome )();
	}

	function init() {
		wireConnectionControls();
		loadCurrentView();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
