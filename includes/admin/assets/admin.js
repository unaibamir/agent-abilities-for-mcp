/* global aafmAdmin */
/**
 * Admin UI for Agent Abilities for MCP.
 *
 * Every value that comes back from an AJAX response is treated as untrusted and reaches
 * the DOM through textContent only - this file never assigns innerHTML, so there is no
 * raw-HTML sink to audit. All requests carry the admin nonce and same-origin credentials.
 */
( () => {
	'use strict';

	class AafmAdmin {
		#ajaxUrl = aafmAdmin.ajaxUrl;
		#nonce = aafmAdmin.nonce;
		#abilitiesDirty = false;
		#refreshDirty = null;

		/**
		 * Read a localized string, falling back to its English source when the
		 * bag is missing (keeps the UI legible even if wp_localize_script fails).
		 *
		 * @param {string} key      Key in the aafmAdmin.i18n bag.
		 * @param {string} fallback English source string.
		 * @return {string} The localized string, or the fallback.
		 */
		#t( key, fallback ) {
			return aafmAdmin?.i18n?.[ key ] ?? fallback;
		}

		/**
		 * Fill a printf-style template (%s, %d, %1$s, %2$s) with positional values.
		 * Mirrors the sprintf flavours used in the PHP-side translations so the
		 * rendered English stays byte-identical to the old hardcoded strings.
		 *
		 * @param {string}        template printf-style template.
		 * @param {...(string|number)} args Positional substitutions.
		 * @return {string} The formatted string.
		 */
		#format( template, ...args ) {
			let auto = 0;
			return template.replace( /%%|%(\d+\$)?[sd]/g, ( match, pos ) => {
				if ( '%%' === match ) {
					return '%';
				}
				const index = pos ? Number( pos.slice( 0, -1 ) ) - 1 : auto++;
				return String( args[ index ] ?? '' );
			} );
		}

		constructor() {
			this.#bindCopy();
			this.#bindOsTabs();
			this.#bindClientPicker();
			this.#bindOauthClientPicker();
			this.#bindSubjectTabs();
			this.#bindAbilitiesSearch();
			this.#bindSectionToggles();
			this.#bindEnableReads();
			this.#bindEnableWrites();
			this.#bindIntegrationToggles();
			this.#bindIntegrationFilters();
			this.#bindSaveAbilities();
			this.#bindSaveIntegrations();
			this.#bindSaveBridge();
			this.#bindBridgeFilter();
			this.#bindBridgeConfirm();
			this.#bindBridgeBulk();
			this.#bindBridgeReview();
			this.#bindBridgeStarter();
			this.#bindSaveSettings();
			this.#bindMetaChips();
			this.#bindCreateUser();
			this.#bindTestConnection();
			this.#bindDoctor();
			this.#bindReviewInbox();
			this.#bindChanges();
			this.#bindClearLog();
			this.#bindBackupVerify();
			this.#bindNotifyTest();
			this.#bindLogPaginationAndFilters();
			this.#bindResetPlugin();
			this.#bindConnectionTabs();
			this.#bindLifetimesCard();
			this.#bindGrantControls();
			this.#bindAppPasswordRevoke();
			this.#bindPauseAll();
			this.#bindOauthRevoke();
			this.#bindOauthPagination();
			this.#focusCardAfterReload();
			this.#bindStaleTokens();
			this.#bindClientAgentToggle();
			this.#bindAllowlist();
			this.#bindQuickConnect();
			this.#bindPlaybooks();
			this.#bindDirtyDots();
			this.#revealActiveNavTab();
			this.#markFloatingNotices();
		}

		/**
		 * Mark a pop-up another plugin prints between the header and the tabs, so that the margins
		 * which line notices up with the cards (admin.css) do not shift it.
		 */
		#markFloatingNotices() {
			document.querySelectorAll( '.aafm-head-wrap ~ div:not(.wrap)' ).forEach( ( el ) => {
				el.classList.toggle( 'aafm-floating', [ 'fixed', 'absolute' ].includes( getComputedStyle( el ).position ) );
			} );
		}

		/**
		 * On a phone the tab strip is one row that scrolls sideways (admin.css), so bring the
		 * current tab into view inside it. Only the strip scrolls, never the page.
		 */
		#revealActiveNavTab() {
			const active = document.querySelector( '.aafm-wrap .nav-tab-wrapper .nav-tab-active' );
			const strip = active?.closest( '.nav-tab-wrapper' );
			if ( ! active || ! strip || strip.scrollWidth <= strip.clientWidth ) {
				return;
			}
			strip.scrollLeft = active.offsetLeft - ( strip.clientWidth - active.offsetWidth ) / 2;
		}

		/**
		 * Show a dot on the current tab while one of its saved controls differs from what was
		 * last loaded or saved. Integrations, Plugins' own tools, Settings, Connection and Playbooks only.
		 * Controls whose value no Save on the tab stores are left out.
		 */
		#bindDirtyDots() {
			const slug = new URLSearchParams( window.location.search ).get( 'tab' ) ?? 'dashboard';
			if ( ! [ 'integrations', 'bridge', 'settings', 'connection', 'playbooks' ].includes( slug ) ) {
				return;
			}
			const dot = document.querySelector( `.nav-tab[data-tab="${ slug }"] .aafm-dirty-dot` );
			if ( ! dot ) {
				return;
			}
			const sr = dot.nextElementSibling;
			const untracked =
				'[data-aafm-untracked], .aafm-integration-filter, .aafm-doctor, .aafm-app-password-fallback, .aafm-allowlist-add, .aafm-qc-overlay, .aafm-client-agent-toggle';
			const controls = () =>
				Array.from(
					document.querySelectorAll(
						'.aafm-wrap input:not([type="hidden"]):not([type="search"]), .aafm-wrap select, .aafm-wrap textarea'
					)
				).filter( ( c ) => ! c.closest( untracked ) );
			controls().forEach( ( c ) => {
				c.dataset.aafmSaved ??= this.#controlValue( c );
			} );
			const refresh = () => {
				const dirty = controls().some( ( c ) => this.#controlValue( c ) !== c.dataset.aafmSaved );
				dot.hidden = ! dirty;
				if ( sr ) {
					sr.hidden = ! dirty;
				}
			};
			document.addEventListener( 'input', refresh );
			document.addEventListener( 'change', refresh );
			this.#refreshDirty = refresh;
		}

		/**
		 * @param {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} c A form control.
		 * @return {string} The value the dirty check compares.
		 */
		#controlValue( c ) {
			if ( 'checkbox' === c.type || 'radio' === c.type ) {
				return c.checked ? '1' : '0';
			}
			return c.value;
		}

		/**
		 * The values of every control under an element, to record as saved once a request that sent them succeeds.
		 *
		 * @param {Element} root The form, card or row about to be saved.
		 * @return {Map<Element,string>} Control to value.
		 */
		#snapshot( root ) {
			return new Map(
				Array.from( root.querySelectorAll( 'input, select, textarea' ), ( c ) => [ c, this.#controlValue( c ) ] )
			);
		}

		/**
		 * Show the value the server confirmed for a control, unless it was edited while the request was
		 * in flight: that edit is kept, and the confirmed value becomes the saved baseline either way, so
		 * the edited control keeps its dot.
		 *
		 * @param {Map<Element,string>}                                   sent    The snapshot taken before the request.
		 * @param {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} control The control the server answered for.
		 * @param {string}                                                value   The confirmed value ('1' or '0' for a checkbox).
		 */
		#applyServerValue( sent, control, value ) {
			if ( this.#controlValue( control ) === sent.get( control ) ) {
				if ( 'checkbox' === control.type ) {
					control.checked = '1' === value;
				} else {
					control.value = value;
				}
			}
			sent.set( control, value );
		}

		/**
		 * Mark the controls a successful save covered as saved. Callers always pass the element
		 * they saved, never the document, so an unsaved edit elsewhere on the tab keeps its dot.
		 * With a snapshot taken before the request, a control edited while it was in flight keeps its dot.
		 *
		 * @param {Element}                  root The saved form, card or row.
		 * @param {Map<Element,string>|null} sent The values the request carried, or null for the current ones.
		 */
		#markClean( root, sent = null ) {
			root.querySelectorAll( 'input, select, textarea' ).forEach( ( c ) => {
				c.dataset.aafmSaved = sent?.get( c ) ?? this.#controlValue( c );
			} );
			this.#refreshDirty?.();
		}

		/**
		 * One loading placeholder bar.
		 *
		 * @return {HTMLSpanElement} The placeholder.
		 */
		#skeleton() {
			const bar = document.createElement( 'span' );
			bar.className = 'aafm-skeleton';
			return bar;
		}

		/**
		 * Replace a table body with placeholder rows while its data loads.
		 *
		 * @param {HTMLTableSectionElement} tbody   The table body.
		 * @param {number}                  columns Cells per row.
		 * @param {number}                  rows    Row count.
		 */
		#skeletonRows( tbody, columns, rows = 5 ) {
			tbody.replaceChildren(
				...Array.from( { length: rows }, () => {
					const tr = document.createElement( 'tr' );
					for ( let i = 0; i < columns; i++ ) {
						const td = document.createElement( 'td' );
						td.append( this.#skeleton() );
						tr.append( td );
					}
					return tr;
				} )
			);
		}

		/**
		 * Wire the client picker (the .aafm-client cards in #aafm-clients).
		 *
		 * Clicking a card marks it .on (clearing its siblings) and swaps the primary
		 * config blocks to that client's snippet. The per-client unix payload already
		 * lives on the matching .aafm-quickstart-card's data-config, so the unix block
		 * is taken verbatim from there. Clients differ only by the JSON root key
		 * (VS Code uses "servers"; everyone else uses "mcpServers"), so the windows
		 * block - which has no per-client payload in the markup - is reconciled by
		 * rewriting just that root key. Both updates touch textContent / data-copy
		 * only, never innerHTML.
		 *
		 * @param {string} text   A rendered snippet (JSON text).
		 * @param {string} client The selected client slug.
		 * @return {string} The snippet with its root key matched to the client.
		 */
		#applyRootKey( text, client ) {
			const wanted = 'vscode' === client ? 'servers' : 'mcpServers';
			// Rewrite only a "servers"/"mcpServers" that is acting as an OBJECT KEY - i.e.
			// immediately followed by a colon and an opening brace (allowing whitespace).
			// Matching the key role rather than the bare token means an arbitrary server
			// name or value that happens to contain the word "servers" is never rewritten.
			// The capture group preserves the original colon/brace spacing.
			return text.replace(
				/"(?:mcp)?[sS]ervers"(\s*:\s*\{)/,
				`"${ wanted }"$1`
			);
		}

		/**
		 * Rewrite the WP_API_USERNAME value in a rendered snippet to a new agent login.
		 *
		 * The App-Password config snippets are rendered server-side naming the agent login known
		 * at page load (the 'mcp-agent' seed on a fresh install). After the operator creates the
		 * agent user in the same session without reloading, those snippets still name the seed, a
		 * user that does not exist. This swaps the value in place so a copied config names the real
		 * account. Only the "WP_API_USERNAME" value is touched, matched by its key role so an
		 * unrelated value that happens to contain the same text is never rewritten. The login is
		 * JSON-escaped so a value carrying a quote or backslash cannot break the JSON.
		 *
		 * @param {string} text  A rendered snippet (JSON text).
		 * @param {string} login The agent login to write in.
		 * @return {string} The snippet with its WP_API_USERNAME value replaced.
		 */
		#applyAgentLogin( text, login ) {
			const value = JSON.stringify( login ).slice( 1, -1 );
			return text.replace(
				/("WP_API_USERNAME"\s*:\s*")(?:[^"\\]|\\.)*(")/,
				( _match, before, after ) => `${ before }${ value }${ after }`
			);
		}

		/**
		 * Repoint every App-Password config snippet at a just-created agent login.
		 *
		 * Mirrors the server render's substitution for the same-session create flow: the default
		 * OS blocks and every quickstart card are rewritten in place (textContent, data-copy, and
		 * the card's data-config), scoped strictly to the App-Password fallback so no OAuth snippet
		 * is touched. Both updates touch textContent / dataset only, never innerHTML. A no-op when
		 * the login is empty or the fallback subtree is not on the page.
		 *
		 * @param {string} login The login the server just created and marked.
		 */
		#retargetSnippetLogin( login ) {
			if ( ! login ) {
				return;
			}
			const root = document.querySelector( '.aafm-app-password-fallback' );
			if ( ! root ) {
				return;
			}
			// Default OS blocks: the <pre> plus its copy button's data-copy.
			root.querySelectorAll( '.aafm-snippet[data-os]' ).forEach( ( block ) => {
				const pre = block.querySelector( 'pre' );
				if ( ! pre ) {
					return;
				}
				const next = this.#applyAgentLogin( pre.textContent, login );
				pre.textContent = next;
				const copy = block.querySelector( '.aafm-copy' );
				if ( copy ) {
					copy.dataset.copy = next;
				}
			} );
			// Quickstart cards: the data-config payload the client picker reads, plus the card's
			// own <pre> and copy button.
			root.querySelectorAll( '.aafm-quickstart-card' ).forEach( ( card ) => {
				if ( card.dataset.config ) {
					card.dataset.config = this.#applyAgentLogin(
						card.dataset.config,
						login
					);
				}
				const pre = card.querySelector( 'pre' );
				if ( ! pre ) {
					return;
				}
				const next = this.#applyAgentLogin( pre.textContent, login );
				pre.textContent = next;
				const copy = card.querySelector( '.aafm-copy' );
				if ( copy ) {
					copy.dataset.copy = next;
				}
			} );
		}

		#bindClientPicker() {
			// Scope strictly to the App-Password fallback subtree. The OAuth picker has
			// its own #bindOauthClientPicker and must never be touched here.
			const root = document.querySelector( '.aafm-app-password-fallback' );
			const cards = root
				? root.querySelectorAll( '#aafm-clients .aafm-client' )
				: document.querySelectorAll( '#aafm-clients .aafm-client' );
			if ( ! cards.length ) {
				return;
			}
			const list = Array.from( cards );
			const select = ( card ) => {
					list.forEach( ( c ) => {
						const on = c === card;
						c.classList.toggle( 'on', on );
						// The cards are radios in a radiogroup; aria-checked carries the same
						// selected state to assistive tech that .on carries visually.
						c.setAttribute( 'aria-checked', String( on ) );
					} );
					this.#rovingTabindex( list, card );

					const client = card.dataset.client ?? '';
					// The matching quickstart card carries the ready-made unix snippet.
					// Search within the fallback root only - never touch OAuth elements.
					const searchRoot = root ?? document;
					const source = searchRoot.querySelector(
						`.aafm-quickstart-card[data-client="${ client }"]`
					);
					const unixCfg = source?.dataset.config ?? '';

					// Update only snippet blocks within the App-Password fallback, never
					// the OAuth card's .aafm-snippet elements.
					searchRoot
						.querySelectorAll( '.aafm-snippet[data-os]' )
						.forEach( ( block ) => {
							const pre = block.querySelector( 'pre' );
							const copy = block.querySelector( '.aafm-copy' );
							if ( ! pre ) {
								return;
							}
							let next;
							if ( 'unix' === block.dataset.os && unixCfg ) {
								next = unixCfg;
							} else {
								// No per-client windows payload exists; reconcile the
								// already-rendered block's root key to the client.
								next = this.#applyRootKey( pre.textContent, client );
							}
							pre.textContent = next;
							if ( copy ) {
								copy.dataset.copy = next;
							}
						} );
			};
			list.forEach( ( card ) => {
				card.addEventListener( 'click', () => select( card ) );
			} );
			this.#wireTablistKeys( list, select );
		}

		/**
		 * Wire the OAuth client picker (the .aafm-client cards in #aafm-oauth-clients).
		 *
		 * Clicking a card marks it .on (clearing its siblings) and shows the matching
		 * .aafm-oauth-panel[data-client] while hiding all others. The panels already
		 * contain the correct pre-rendered snippet for each client, so no DOM rewriting
		 * is needed beyond the visibility toggle.
		 */
		#bindOauthClientPicker() {
			const cards = document.querySelectorAll( '#aafm-oauth-clients .aafm-client' );
			if ( ! cards.length ) {
				return;
			}
			const list = Array.from( cards );
			const select = ( card ) => {
				list.forEach( ( c ) => {
					const on = c === card;
					c.classList.toggle( 'on', on );
					c.setAttribute( 'aria-checked', String( on ) );
				} );
				this.#rovingTabindex( list, card );

				const client = card.dataset.client ?? '';
				document
					.querySelectorAll( '.aafm-oauth-panel[data-client]' )
					.forEach( ( panel ) => {
						panel.hidden = panel.dataset.client !== client;
					} );
			};
			list.forEach( ( card ) => {
				card.addEventListener( 'click', () => select( card ) );
			} );
			this.#wireTablistKeys( list, select );
		}

		/**
		 * Wire Arrow/Home/End keyboard navigation across one WAI-ARIA tablist.
		 *
		 * Implements the roving-tabindex contract: exactly one tab is in the tab
		 * sequence (tabindex 0) at a time, the rest are -1. Left/Up selects the
		 * previous tab, Right/Down the next (both wrap), Home/End jump to the ends.
		 * Each keyboard move calls activate() so the matching panel shows and moves
		 * focus to the now-current tab - automatic activation, the common pattern
		 * for a small static tab set.
		 *
		 * @param {NodeListOf<HTMLElement>|Array<HTMLElement>} tabs     The tab buttons, in DOM order.
		 * @param {(tab: HTMLElement) => void}                 activate Selects a tab (updates state + panels).
		 */
		#wireTablistKeys( tabs, activate ) {
			const list = Array.from( tabs );
			list.forEach( ( tab, index ) => {
				tab.addEventListener( 'keydown', ( e ) => {
					let target = null;
					switch ( e.key ) {
						case 'ArrowLeft':
						case 'ArrowUp':
							target = list[ ( index - 1 + list.length ) % list.length ];
							break;
						case 'ArrowRight':
						case 'ArrowDown':
							target = list[ ( index + 1 ) % list.length ];
							break;
						case 'Home':
							target = list[ 0 ];
							break;
						case 'End':
							target = list[ list.length - 1 ];
							break;
						default:
							return;
					}
					e.preventDefault();
					activate( target );
					target.focus();
				} );
			} );
		}

		/**
		 * Apply roving tabindex across a tablist after a selection change: the active
		 * tab is the only one reachable with Tab (tabindex 0); the rest are -1.
		 *
		 * @param {Array<HTMLElement>} list   The tab buttons.
		 * @param {HTMLElement}        active The now-selected tab.
		 */
		#rovingTabindex( list, active ) {
			list.forEach( ( t ) => {
				t.setAttribute( 'tabindex', t === active ? '0' : '-1' );
			} );
		}

		#bindSubjectTabs() {
			const tabs = document.querySelectorAll( '.aafm-subject-tab' );
			if ( ! tabs.length ) {
				return;
			}
			const list = Array.from( tabs );
			const activate = ( tab ) => {
				const subject = tab.dataset.subject;
				list.forEach( ( t ) => {
					const active = t === tab;
					t.classList.toggle( 'is-active', active );
					t.setAttribute( 'aria-selected', active ? 'true' : 'false' );
				} );
				this.#rovingTabindex( list, tab );
				// "all" shows every panel under its subject label; any other tab shows one panel.
				const all = 'all' === subject;
				document
					.querySelectorAll( '.aafm-subject-panel[data-subject]' )
					.forEach( ( panel ) => {
						panel.hidden = ! all && panel.dataset.subject !== subject;
						const label = this.#abilitiesPanelLabel( panel );
						if ( label ) {
							label.hidden = ! all;
						}
					} );
				const allPanel = document.getElementById( 'aafm-subject-panel-all' );
				if ( allPanel ) {
					allPanel.hidden = ! all;
				}
				// A click and an Arrow/Home/End key both land here (the
				// keydown handler wired by #wireTablistKeys() calls this same function), so
				// dispatching from one place lets #bindAbilitiesSearch() clear a stale query on
				// either input method instead of only on click.
				document.dispatchEvent( new CustomEvent( 'aafm-subject-tab-change' ) );
			};
			list.forEach( ( tab ) => {
				tab.addEventListener( 'click', () => activate( tab ) );
			} );
			this.#wireTablistKeys( list, activate );
		}

		/**
		 * Get-or-create the small subject label admin.js shows above a panel's own heading
		 * while a cross-tab search has more than one panel visible at once. The panel's own
		 * <h2> is only ever a count ("27 / 27 enabled"), never the subject name, so there is
		 * nothing on the panel itself to point at - built from data-subject-label
		 * (page.php), which page.php escapes and the browser decodes like any other
		 * attribute, so this is textContent on trusted data, not a new HTML sink.
		 *
		 * @param {HTMLElement} panel A .aafm-subject-panel.
		 * @return {HTMLElement|null} The label element, or null if the panel has no label to show.
		 */
		#abilitiesPanelLabel( panel ) {
			const text = panel.dataset.subjectLabel;
			if ( ! text ) {
				return null;
			}
			let label = panel.querySelector( ':scope > .aafm-subject-search-label' );
			if ( ! label ) {
				label = document.createElement( 'p' );
				label.className = 'aafm-subject-search-label';
				label.textContent = text;
				panel.prepend( label );
			}
			return label;
		}

		/**
		 * Search field on the Abilities tab: filters every .aafm-ability-row across every
		 * sub-tab by its own text, the same row.textContent match #bindBridgeFilter() already
		 * uses for the bridge directory. Unlike that filter, a match here can live on a panel
		 * other than the one currently open, so a query reveals every panel with at least one
		 * match instead of only filtering within the active panel.
		 *
		 * Hiding is via the `hidden` attribute only, on rows and panels that already exist in
		 * the DOM - never moved, cloned, or disabled - so a hidden-by-search checkbox keeps its
		 * name and checked state and still submits with the rest of the form
		 * (aafm_render_abilities_tab()'s own docblock states every panel submits regardless of
		 * visibility).
		 */
		#bindAbilitiesSearch() {
			const search = document.getElementById( 'aafm-abilities-search' );
			const form = document.getElementById( 'aafm-abilities-form' );
			if ( ! search || ! form ) {
				return;
			}
			const status = document.getElementById( 'aafm-abilities-search-status' );
			const savebar = form.querySelector( '.aafm-savebar' );
			const panels = Array.from( form.querySelectorAll( '.aafm-subject-panel' ) );

			// Everything in a panel that is not a row container (.aafm-ability-list, one per
			// Reads/Writes group) or the subject label: the heading, the bulk-toggle buttons,
			// the Reads/Writes group headings, and (on some panels) the post-types or meta-key
			// cards. A query hides all of it, `hidden` only, on elements already in the DOM -
			// never moved, cloned, or disabled - so what remains visible is a flat run of
			// ability rows with nothing to separate one subject's matches from the next. Written
			// as a query rather than a fixed class list so a future flat "All abilities" tab can
			// reuse it without maintaining a second copy. .aafm-ability-list is excluded here on
			// purpose - it holds rows, not chrome - and gets its own visibility pass in apply()/
			// clear() below, hidden only once every row inside it is hidden.
			const panelChrome = ( panel ) =>
				panel.querySelectorAll( ':scope > :not(.aafm-ability-list):not(.aafm-subject-search-label)' );

			// The sub-tab a plain click would show right now, so clearing the query restores
			// exactly that panel rather than whichever one a match happened to leave open.
			const activeSubject = () =>
				document.querySelector( '.aafm-subject-tab.is-active' )?.dataset.subject ?? null;

			const setBulkButtonsDisabled = ( panel, disabled ) => {
				panel.querySelectorAll( '.aafm-section-toggle button' ).forEach( ( btn ) => {
					btn.disabled = disabled;
				} );
			};
			// The All tab's bulk controls act on the whole form, hidden rows included, so a
			// query hides and disables them the same way it does each panel's own.
			const allPanel = form.querySelector( '.aafm-subject-all' );

			const clear = () => {
				const subject = activeSubject();
				const all = 'all' === subject;
				if ( allPanel ) {
					allPanel.hidden = ! all;
					setBulkButtonsDisabled( allPanel, false );
				}
				panels.forEach( ( panel ) => {
					panel.hidden = ! all && panel.dataset.subject !== subject;
					panel.querySelectorAll( '.aafm-ability-row' ).forEach( ( row ) => {
						row.hidden = false;
					} );
					panel.querySelectorAll( '.aafm-ability-list' ).forEach( ( list ) => {
						list.hidden = false;
					} );
					panelChrome( panel ).forEach( ( el ) => {
						el.hidden = false;
					} );
					setBulkButtonsDisabled( panel, false );
					const label = panel.querySelector( ':scope > .aafm-subject-search-label' );
					if ( label ) {
						label.hidden = ! all;
					}
				} );
				if ( savebar ) {
					savebar.hidden = false;
				}
				if ( status ) {
					status.textContent = '';
				}
			};

			const apply = () => {
				const query = search.value.trim().toLowerCase();
				if ( '' === query ) {
					clear();
					return;
				}

				if ( allPanel ) {
					allPanel.hidden = true;
					setBulkButtonsDisabled( allPanel, true );
				}
				let matchCount = 0;
				panels.forEach( ( panel ) => {
					let panelMatches = 0;
					panel.querySelectorAll( '.aafm-ability-row' ).forEach( ( row ) => {
						const isMatch = row.textContent.toLowerCase().includes( query );
						row.hidden = ! isMatch;
						if ( isMatch ) {
							panelMatches += 1;
						}
					} );
					// A panel with both a Reads and a Writes list, where the query matches only
					// one of them, would otherwise leave the other as an empty bordered
					// .aafm-card - panelChrome() deliberately skips .aafm-ability-list
					// (it holds rows, not chrome), so nothing else here was hiding it. Hide a
					// list once every row inside it is hidden; #clear() above already restores all
					// of them.
					panel.querySelectorAll( '.aafm-ability-list' ).forEach( ( list ) => {
						list.hidden = 0 === list.querySelectorAll( '.aafm-ability-row:not([hidden])' ).length;
					} );
					panel.hidden = 0 === panelMatches;
					panelChrome( panel ).forEach( ( el ) => {
						el.hidden = true;
					} );
					setBulkButtonsDisabled( panel, true );
					const label = this.#abilitiesPanelLabel( panel );
					if ( label ) {
						label.hidden = 0 === panelMatches;
					}
					matchCount += panelMatches;
				} );

				// A zero-match query leaves the savebar as the only thing still rendered above
				// "No abilities match." - a bare Save button with no rows, heading, or context
				// above it. Hide it with the rest of the empty view, unless there are unsaved changes (the
				// pill then gives it context), and restore it in clear() or when a later keystroke matches.
				if ( savebar ) {
					savebar.hidden = 0 === matchCount && ! this.#abilitiesDirty;
				}
				if ( status ) {
					status.textContent =
						0 === matchCount
							? this.#t( 'abilitiesSearchNone', 'No abilities match.' )
							: this.#format(
									this.#t( 'abilitiesSearchCount', '%s abilities match.' ),
									new Intl.NumberFormat().format( matchCount )
							  );
				}
			};

			search.addEventListener( 'input', apply );

			// A sub-tab change - by click or by Arrow/Home/End (both dispatch this event from
			// #bindSubjectTabs()'s shared activate()) - is a request to see
			// only that one tab, the way it always has been. Reconcile the search box with it
			// rather than leaving a stale query active over a view that no longer matches what it
			// filtered: before this fix, a keyboard move could reveal a panel with no matches
			// while the search box and match count still claimed some existed.
			document.addEventListener( 'aafm-subject-tab-change', () => {
				if ( '' !== search.value ) {
					search.value = '';
					clear();
				}
			} );
		}

		#bindOsTabs() {
			// There are two independent OS-tab groups on the Connection tab: one inside
			// .aafm-oauth-picker and one inside .aafm-app-password-fallback. Each click
			// must only affect the tabs and snippet blocks within its own group's container
			// so the two pickers operate independently of one another.
			const tabs = document.querySelectorAll( '.aafm-os-tab' );
			if ( ! tabs.length ) {
				return;
			}

			// The closest container that holds this tab's sibling tabs and snippet blocks.
			// The OAuth OS tabs sit in .aafm-oauth-picker, but the OAuth snippet blocks live
			// in the sibling .aafm-oauth-panels - both inside .aafm-oauth-card, so scope to
			// the card to reach the snippets while staying clear of the App-Password fallback
			// (a sibling, not nested).
			const containerOf = ( tab ) =>
				tab.closest( '.aafm-oauth-card' ) ??
				tab.closest( '.aafm-app-password-fallback' ) ??
				tab.closest( '.aafm-card' ) ??
				document;

			const activate = ( tab ) => {
				const os = tab.dataset.os;
				const container = containerOf( tab );
				const siblings = Array.from(
					container.querySelectorAll( '.aafm-os-tab' )
				);
				// Update active state only for sibling tabs in the same container.
				siblings.forEach( ( t ) => {
					const active = t === tab;
					t.classList.toggle( 'is-active', active );
					t.setAttribute( 'aria-selected', active ? 'true' : 'false' );
				} );
				// Roving tabindex: only the active tab is in the tab sequence.
				this.#rovingTabindex( siblings, tab );
				// Toggle snippet visibility only within this container.
				container
					.querySelectorAll( '.aafm-snippet[data-os]' )
					.forEach( ( box ) => {
						box.hidden = box.dataset.os !== os;
					} );
			};

			// Set the initial roving tabindex per container so keyboard focus enters at the
			// active tab, then wire click + Arrow/Home/End within each container's tab group.
			const seen = new Set();
			tabs.forEach( ( tab ) => {
				tab.addEventListener( 'click', () => activate( tab ) );

				const container = containerOf( tab );
				if ( seen.has( container ) ) {
					return;
				}
				seen.add( container );
				const group = Array.from(
					container.querySelectorAll( '.aafm-os-tab' )
				);
				const current =
					group.find( ( t ) => t.classList.contains( 'is-active' ) ) ?? group[ 0 ];
				this.#rovingTabindex( group, current );
				this.#wireTablistKeys( group, activate );
			} );
		}

		/**
		 * POST a prepared body to admin-ajax. The one place the admin script calls fetch.
		 *
		 * @param {URLSearchParams} body The form body, action and nonce included.
		 * @return {Promise<*>} The decoded JSON, or undefined when the request or the parse failed.
		 */
		async #postBody( body ) {
			try {
				const res = await fetch( this.#ajaxUrl, {
					method: 'POST',
					body,
					credentials: 'same-origin',
				} );
				return await res.json();
			} catch {
				return undefined;
			}
		}

		/**
		 * POST an admin-ajax action with the nonce attached. Returns the parsed JSON,
		 * or a synthetic failure object so callers never have to try/catch the transport.
		 *
		 * @param {string} action admin-ajax action name.
		 * @param {Object} data   Extra form fields.
		 * @return {Promise<Object>} The decoded JSON response.
		 */
		async #post( action, data = {} ) {
			const body = new URLSearchParams( { action, nonce: this.#nonce } );
			// An array value goes out as one field per item (name it with [] for PHP to read a list).
			for ( const [ name, value ] of Object.entries( data ) ) {
				( Array.isArray( value ) ? value : [ value ] ).forEach( ( item ) => body.append( name, item ) );
			}
			return ( await this.#postBody( body ) ) ?? {
				success: false,
				data: { message: this.#t( 'requestFailed', 'Request failed.' ) },
			};
		}

		#bindCopy() {
			document.querySelectorAll( '.aafm-copy' ).forEach( ( btn ) => {
				// Swap only the label so a leading SVG icon is preserved across the
				// "Copied" flash; fall back to the button itself for icon-less buttons.
				const label = btn.querySelector( '.aafm-copy-label' ) ?? btn;
				const original = label.textContent;
				let revertTimer = null;
				btn.addEventListener( 'click', async () => {
					try {
						await navigator.clipboard.writeText( btn.dataset.copy ?? '' );
						label.textContent = this.#t( 'copyCopied', 'Copied' );
					} catch {
						label.textContent = this.#t( 'copyFallback', 'Press Ctrl+C' );
					}
					// Clear any pending revert from a quick second click, then restore the label.
					if ( revertTimer ) {
						clearTimeout( revertTimer );
					}
					revertTimer = setTimeout( () => {
						label.textContent = original;
						revertTimer = null;
					}, 1500 );
				} );
			} );
		}

		/**
		 * "Enable all reads" on both the Abilities and Integrations tabs.
		 *
		 * Read-only mode is a ceiling, not a bulk action: turning it on deliberately enables
		 * nothing. This is the explicit, operator-initiated convenience that replaces what it
		 * refuses to do for you - it ticks every read in the section or card it sits in and
		 * nothing else, one time, visibly, and undoable by unticking.
		 *
		 * Scoped by walking up to the panel (Abilities) or the card (Integrations and Bridge,
		 * whose group <details> carries .aafm-integration-card too) that the button renders
		 * inside, so one binding serves all three tabs. Every ability row on every tab carries
		 * data-risk, so "read" is read off the server-rendered row rather than guessed from a
		 * label. A locked row emits no checkbox at all, so this can never sweep one in.
		 *
		 * Both field names are matched because the Bridge tab posts bridged_abilities[] through
		 * its own AJAX save while the other two post aafm_abilities[]. Disabled inputs are
		 * excluded in the selector, matching #bindBridgeBulk. No confirm strip needs hiding the
		 * way the bridge bulk control does: a row is only data-risk="read" when its annotations
		 * say readonly and not destructive, and the confirm strip only renders on a destructive
		 * row, so a read row never has one.
		 */
		#bindEnableReads() {
			document.querySelectorAll( '.aafm-enable-reads' ).forEach( ( btn ) => {
				btn.addEventListener( 'click', () => {
					// The All tab's controls sit outside every panel, so they reach the form.
					const scope = btn.closest(
						'.aafm-subject-panel, .aafm-integration-card, #aafm-abilities-form'
					);
					if ( ! scope ) {
						return;
					}
					const boxes = scope.querySelectorAll(
						'.aafm-ability-row[data-risk="read"] input[type="checkbox"][name="aafm_abilities[]"]:not([disabled]), .aafm-ability-row[data-risk="read"] input[type="checkbox"][name="bridged_abilities[]"]:not([disabled])'
					);
					boxes.forEach( ( b ) => {
						b.checked = true;
					} );
					// Setting .checked fires no event, so tell the unsaved-changes dot directly.
					this.#refreshDirty?.();
				} );
			} );
		}

		/**
		 * "Enable all writes" on the Abilities and Integrations tabs.
		 *
		 * The write-side counterpart to #bindEnableReads, and it exists because the bulk
		 * affordance used to cover only the safe half: an operator who wanted reads plus a
		 * couple of writes had to tick each write by hand, which is how a site ends up with
		 * "Upload media" on and "Update media" off and an agent that cannot set alt text.
		 *
		 * Scoped the same way and additive the same way - it ticks, never unticks, so it can
		 * never silently switch off a working configuration, and unticking undoes it.
		 *
		 * What counts as a write is read off the server-rendered row, never guessed: data-risk
		 * is exactly "write", so destructive rows are excluded by class, and data-high-risk is
		 * absent, so the ten money-and-identity abilities stay out even after the operator
		 * unlocks that category (all ten are risk="write", so risk alone would sweep them in).
		 * A locked row emits no checkbox at all, so read-only mode and a shut high-risk floor
		 * are already unreachable here. That leaves nothing destructive or high-risk in range,
		 * which is why this control needs no confirm where "Enable all" does.
		 *
		 * The Abilities and Integrations tabs render the button, both posting aafm_abilities[],
		 * so only that name is matched; the scope roots mirror #bindEnableReads.
		 */
		#bindEnableWrites() {
			document.querySelectorAll( '.aafm-enable-writes' ).forEach( ( btn ) => {
				btn.addEventListener( 'click', () => {
					// The All tab's controls sit outside every panel, so they reach the form.
					const scope = btn.closest(
						'.aafm-subject-panel, .aafm-integration-card, #aafm-abilities-form'
					);
					if ( ! scope ) {
						return;
					}
					const boxes = scope.querySelectorAll(
						'.aafm-ability-row[data-risk="write"]:not([data-high-risk]):not([data-own-switch]) input[type="checkbox"][name="aafm_abilities[]"]:not([disabled])'
					);
					boxes.forEach( ( b ) => {
						b.checked = true;
					} );
					// Setting .checked fires no event, so tell the unsaved-changes dot directly.
					this.#refreshDirty?.();
				} );
			} );
		}

		/**
		 * Per-section "Enable all / Disable all" buttons on the Abilities tab.
		 * Toggles every ability checkbox inside the button's subject panel. When the
		 * action would enable a section that holds a destructive ability, confirm first.
		 */
		#bindSectionToggles() {
			const buttons = document.querySelectorAll( '.aafm-section-toggle-all' );
			buttons.forEach( ( btn ) => {
				btn.addEventListener( 'click', () => {
					const subject = btn.dataset.subject;
					const panel =
						'all' === subject
							? btn.closest( '#aafm-abilities-form' )
							: document.querySelector( `.aafm-subject-panel[data-subject="${ subject }"]` );
					if ( ! panel ) {
						return;
					}
					const boxes = panel.querySelectorAll(
						'input[type="checkbox"][name="aafm_abilities[]"]'
					);
					// A row that needs its own tick never makes this an enable click on its own.
					const enabling = Array.from( boxes ).some(
						( b ) => ! b.checked && ! b.closest( '.aafm-ability-row' )?.hasAttribute( 'data-own-switch' )
					);
					if ( enabling && btn.dataset.hasDestructive === '1' ) {
						const msg = this.#t(
							'sectionToggleConfirm',
							'This section includes destructive abilities (trash/delete). Enable all of them?'
						);
						if ( ! window.confirm( msg ) ) {
							return;
						}
					}
					boxes.forEach( ( b ) => {
						// The Studio import needs its own tick; Disable all still clears it.
						if ( enabling && b.closest( '.aafm-ability-row' )?.hasAttribute( 'data-own-switch' ) ) {
							return;
						}
						b.checked = enabling;
					} );
					// Setting .checked fires no event, so tell the unsaved-changes dot directly.
					this.#refreshDirty?.();
				} );
			} );
		}

		/**
		 * Per-integration "Enable all / Disable all" buttons on the Integrations tab.
		 * Toggles every ability checkbox inside the button's integration card. When the
		 * action would enable a card that holds a PII/destructive ability, confirm first.
		 */
		#bindIntegrationToggles() {
			const buttons = document.querySelectorAll(
				'.aafm-integration-toggle-all'
			);
			buttons.forEach( ( btn ) => {
				btn.addEventListener( 'click', () => {
					const subject = btn.dataset.subject;
					const card = document.querySelector(
						`.aafm-integration-${ subject }`
					);
					if ( ! card ) {
						return;
					}
					const boxes = card.querySelectorAll(
						'input[type="checkbox"][name="aafm_abilities[]"]'
					);
					// A row that needs its own tick never makes this an enable click on its own.
					const enabling = Array.from( boxes ).some(
						( b ) => ! b.checked && ! b.closest( '.aafm-ability-row' )?.hasAttribute( 'data-own-switch' )
					);
					if ( enabling && btn.dataset.hasSensitive === '1' ) {
						const msg = btn.dataset.confirm || this.#t(
							'integrationToggleConfirm',
							'These abilities can read and change personal data such as customer details and orders. Turn all of them on?'
						);
						if ( ! window.confirm( msg ) ) {
							return;
						}
					}
					boxes.forEach( ( b ) => {
						// The Studio import needs its own tick; Disable all still clears it.
						if ( enabling && b.closest( '.aafm-ability-row' )?.hasAttribute( 'data-own-switch' ) ) {
							return;
						}
						b.checked = enabling;
					} );
					// Setting .checked fires no event, so tell the unsaved-changes dot directly.
					this.#refreshDirty?.();
				} );
			} );
		}

		/**
		 * Per-card "Search abilities" + All/Read Only/Write filter on the Integrations tab.
		 * Scoped to each .aafm-integration-card: the search query and the chosen risk are
		 * ANDed, and matching is done against each row's data-risk plus its textContent (label,
		 * name, and hint are all server-rendered text, so reading textContent is safe). Hiding
		 * is via the `hidden` attribute only - no markup is built from data, so there is no
		 * HTML sink. The filter works the same on inactive cards (the rows are disabled but
		 * still in the DOM). Filter controls never touch the form submit.
		 */
		#bindIntegrationFilters() {
			const filters = document.querySelectorAll( '.aafm-integration-filter' );
			filters.forEach( ( filter ) => {
				const card = filter.closest( '.aafm-integration-card' );
				if ( ! card ) {
					return;
				}
				const search = filter.querySelector( '.aafm-integration-search' );
				const riskButtons = filter.querySelectorAll( '.aafm-filter-btn' );
				const rows = card.querySelectorAll( '.aafm-ability-row' );

				let query = '';
				let risk = 'all';

				const apply = () => {
					rows.forEach( ( row ) => {
						const rowRisk = row.dataset.risk ?? 'read';
						// "write" groups both write and destructive; "read" matches read only.
						const riskOk =
							'all' === risk ||
							( 'read' === risk && 'read' === rowRisk ) ||
							( 'write' === risk && 'read' !== rowRisk );
						const textOk =
							'' === query ||
							row.textContent.toLowerCase().includes( query );
						row.hidden = ! ( riskOk && textOk );
					} );
				};

				if ( search ) {
					search.addEventListener( 'input', () => {
						query = search.value.trim().toLowerCase();
						apply();
					} );
				}

				riskButtons.forEach( ( btn ) => {
					btn.addEventListener( 'click', () => {
						risk = btn.dataset.filterRisk ?? 'all';
						riskButtons.forEach( ( b ) => {
							const on = b === btn;
							b.classList.toggle( 'is-active', on );
							b.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
						} );
						apply();
					} );
				} );
			} );
		}

		/**
		 * Patch the enabled-count numbers in a saved form back to what the server actually
		 * persisted, instead of leaving them showing whatever was on the page before the save
		 * (e.g. a WooCommerce card stuck on "0 / 52" right after a successful save).
		 *
		 * Membership in `enabledList` - the AJAX response's authoritative enabled list - is
		 * what decides each count, never a checkbox's own .checked state: a save can legally
		 * persist something other than exactly what was submitted (a locked high-risk ability
		 * silently dropped, an off-scope ability preserved from the stored option), so reading
		 * .checked would still show intent instead of reality in those cases. The set of
		 * checkbox VALUES within each scope (the denominator) is stable and safe to read
		 * straight off the DOM; only membership in the enabled set comes from the server.
		 *
		 * Three scopes are patched, each carrying its own `.aafm-enabled-num` span server-side:
		 * an integration card's header (Integrations tab), a subject panel's heading, and a
		 * Reads/Writes group's heading (both Abilities tab). A card/panel/group with no such
		 * span (the Bridge tab's cards show no enabled count at all) is left alone.
		 *
		 * @param {Element}  scopeRoot   The form to search within.
		 * @param {string[]} enabledList The enabled ability names the server just confirmed.
		 */
		#refreshLocalCounts( scopeRoot, enabledList ) {
			const enabledSet = new Set( enabledList );
			const countEnabled = ( container ) =>
				[
					...container.querySelectorAll(
						'input[name="aafm_abilities[]"]'
					),
				].filter( ( box ) => enabledSet.has( box.value ) ).length;

			scopeRoot
				.querySelectorAll( '.aafm-integration-card' )
				.forEach( ( card ) => {
					const num = card.querySelector(
						'.aafm-integration-count .aafm-enabled-num'
					);
					if ( num ) {
						num.textContent = String( countEnabled( card ) );
					}
				} );

			scopeRoot
				.querySelectorAll( '.aafm-subject-panel' )
				.forEach( ( panel ) => {
					const num = panel.querySelector(
						'.aafm-subject-heading .aafm-enabled-num'
					);
					if ( num ) {
						num.textContent = String( countEnabled( panel ) );
					}
				} );

			scopeRoot
				.querySelectorAll( '.aafm-ability-group-head' )
				.forEach( ( head ) => {
					const num = head.querySelector( '.aafm-enabled-num' );
					const list = head.nextElementSibling;
					if ( num && list ) {
						num.textContent = String( countEnabled( list ) );
					}
				} );
		}

		/**
		 * Save the Integrations tab's per-ability toggles. Posts the
		 * aafm_save_abilities action with the same flat aafm_abilities[] fields the
		 * Abilities tab's page save sends; the stored option is one shared enabled-ability list.
		 */
		#bindSaveIntegrations() {
			const form = document.querySelector( '#aafm-integrations-form' );
			if ( ! form ) {
				return;
			}
			form.addEventListener( 'submit', async ( e ) => {
				e.preventDefault();
				const status = form.querySelector( '.aafm-save-status' );
				const enabled = [
					...form.querySelectorAll(
						'input[name="aafm_abilities[]"]:checked'
					),
				].map( ( i ) => i.value );

				const body = new URLSearchParams();
				body.append( 'action', 'aafm_save_abilities' );
				body.append( 'nonce', this.#nonce );
				enabled.forEach( ( v ) =>
					body.append( 'aafm_abilities[]', v )
				);
				// Send the tab's scope (the integration subjects it owns) so the
				// server merges only these and preserves every off-tab ability from
				// the persisted option - no off-tab state is trusted from the client.
				[
					...form.querySelectorAll( 'input[name="aafm_scope[]"]' ),
				].forEach( ( i ) => body.append( 'aafm_scope[]', i.value ) );

				const sent = this.#snapshot( form );
				if ( status ) {
					status.textContent = this.#t( 'saving', 'Saving…' );
				}
				const json = ( await this.#postBody( body ) ) ?? { success: false };
				if ( json?.success ) {
					this.#refreshLocalCounts(
						form,
						json.data?.enabled ?? []
					);
					this.#markClean( form, sent );
				}
				if ( status ) {
					status.textContent = json?.success
						? this.#t( 'saved', 'Saved' )
						: this.#t( 'errorSaving', 'Error saving' );
				}
			} );
		}

		/**
		 * Save the "Plugins' own tools" toggles. Posts to its OWN action
		 * (aafm_save_bridged_abilities) with its own bridged_abilities[] field, so it never
		 * touches the native enabled-abilities option.
		 */
		#bindSaveBridge() {
			const form = document.querySelector( '#aafm-bridge-form' );
			if ( ! form ) {
				return;
			}
			form.addEventListener( 'submit', async ( e ) => {
				e.preventDefault();
				const status = form.querySelector( '.aafm-save-status' );
				const enabled = [
					...form.querySelectorAll(
						'input[name="bridged_abilities[]"]:checked'
					),
				].map( ( i ) => i.value );

				const body = new URLSearchParams();
				body.append( 'action', 'aafm_save_bridged_abilities' );
				body.append( 'nonce', this.#nonce );
				enabled.forEach( ( v ) =>
					body.append( 'bridged_abilities[]', v )
				);

				const sent = this.#snapshot( form );
				if ( status ) {
					status.textContent = this.#t( 'saving', 'Saving…' );
					status.classList.remove( 'is-error' );
				}
				const json = ( await this.#postBody( body ) ) ?? { success: false };
				if ( json?.success ) {
					this.#markClean( form, sent );
				}
				if ( status ) {
					// Say what failed when the server gives a reason; -1 and 0 are an expired page.
					let text = this.#t( 'errorSaving', 'Error saving' );
					if ( json?.success ) {
						text = this.#t( 'saved', 'Saved' );
					} else if ( -1 === json || 0 === json ) {
						text = this.#t( 'saveExpired', 'Could not save because this page has expired. Copy any unsaved changes, reload the page, and save again.' );
					} else if ( 'string' === typeof json?.data?.message ) {
						text = json.data.message;
					}
					status.textContent = text;
					status.classList.toggle( 'is-error', ! json?.success );
				}
			} );
		}

		/**
		 * Global search + All/Read Only/Write filter for the bridge directory.
		 *
		 * Unlike the per-card integrations filter, this one filter drives every row across all
		 * groups: the query and the chosen risk are ANDed against each row's data-risk plus its
		 * textContent (server-rendered text), and any group (<details>) that contains a match is
		 * auto-opened so results are not hidden inside a collapsed card. "write" groups both write
		 * and destructive; hiding is via the hidden attribute only, so there is no HTML sink.
		 */
		#bindBridgeFilter() {
			const filter = document.querySelector( '#aafm-bridge-filter' );
			const form = document.querySelector( '#aafm-bridge-form' );
			if ( ! filter || ! form ) {
				return;
			}
			const search = filter.querySelector( '.aafm-integration-search' );
			const riskButtons = filter.querySelectorAll( '.aafm-filter-btn' );
			const rows = form.querySelectorAll( '.aafm-ability-row' );
			const groups = form.querySelectorAll( '.aafm-integration-card' );

			let query = '';
			let risk = 'all';

			const apply = () => {
				rows.forEach( ( row ) => {
					const rowRisk = row.dataset.risk ?? 'read';
					const riskOk =
						'all' === risk ||
						( 'read' === risk && 'read' === rowRisk ) ||
						( 'write' === risk && 'read' !== rowRisk );
					const textOk =
						'' === query ||
						row.textContent.toLowerCase().includes( query );
					row.hidden = ! ( riskOk && textOk );
				} );
				// Auto-open groups that contain a visible row (only while filtering).
				const filtering = '' !== query || 'all' !== risk;
				groups.forEach( ( group ) => {
					if ( ! filtering ) {
						return;
					}
					const hasMatch = [
						...group.querySelectorAll( '.aafm-ability-row' ),
					].some( ( r ) => ! r.hidden );
					if ( hasMatch ) {
						group.open = true;
					}
				} );
			};

			if ( search ) {
				search.addEventListener( 'input', () => {
					query = search.value.trim().toLowerCase();
					apply();
				} );
			}
			riskButtons.forEach( ( btn ) => {
				btn.addEventListener( 'click', () => {
					risk = btn.dataset.filterRisk ?? 'all';
					riskButtons.forEach( ( b ) => {
						const on = b === btn;
						b.classList.toggle( 'is-active', on );
						b.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
					} );
					apply();
				} );
			} );
		}

		/**
		 * Destructive-ability confirm for the bridge directory: an inline reveal, never a JS
		 * modal. Flipping a destructive switch on shows the row's .aafm-bridge-confirm strip;
		 * "Enable anyway" keeps it on and hides the strip, "Cancel" flips the switch back off.
		 */
		#bindBridgeConfirm() {
			const form = document.querySelector( '#aafm-bridge-form' );
			if ( ! form ) {
				return;
			}
			form.querySelectorAll(
				'input[name="bridged_abilities[]"][data-destructive="1"]'
			).forEach( ( box ) => {
				const row = box.closest( '.aafm-ability-row' );
				const confirm = row?.querySelector( '.aafm-bridge-confirm' );
				if ( ! confirm ) {
					return;
				}
				const yes = confirm.querySelector( '.aafm-bridge-confirm-yes' );
				const no = confirm.querySelector( '.aafm-bridge-confirm-no' );

				box.addEventListener( 'change', () => {
					if ( box.checked ) {
						confirm.hidden = false;
					} else {
						confirm.hidden = true;
					}
				} );
				if ( yes ) {
					yes.addEventListener( 'click', () => {
						confirm.hidden = true;
					} );
				}
				if ( no ) {
					no.addEventListener( 'click', () => {
						box.checked = false;
						confirm.hidden = true;
					} );
				}
			} );
		}

		/**
		 * Per-group Enable all / Disable all for the bridge directory. Flips every ability
		 * checkbox inside the button's own plugin card (skipping disabled/orphan rows). Bulk
		 * enable is a deliberate action, so it turns destructive abilities on directly and hides
		 * any open per-row confirm strip rather than firing a modal. It never ticks a high-risk
		 * row (data-high-risk), matching the native rule; Disable all still unticks one. The save
		 * reads whatever is checked, so no other wiring is needed.
		 */
		#bindBridgeBulk() {
			const form = document.querySelector( '#aafm-bridge-form' );
			if ( ! form ) {
				return;
			}
			form.querySelectorAll( '[data-bridge-bulk]' ).forEach( ( btn ) => {
				btn.addEventListener( 'click', () => {
					const group = btn.closest( 'details' );
					if ( ! group ) {
						return;
					}
					const enable = 'enable' === btn.dataset.bridgeBulk;
					group
						.querySelectorAll(
							'input[name="bridged_abilities[]"]:not([disabled])'
						)
						.forEach( ( box ) => {
							const row = box.closest( '.aafm-ability-row' );
							if ( enable && row?.hasAttribute( 'data-high-risk' ) ) {
								return;
							}
							box.checked = enable;
							const confirm = row?.querySelector( '.aafm-bridge-confirm' );
							if ( confirm ) {
								confirm.hidden = true;
							}
						} );
					this.#refreshDirty?.();
				} );
			} );
		}

		/**
		 * Mark as reviewed and Mark all as reviewed on the Plugins' own tools review card. They record what
		 * the owner has seen and touch no form control, so no saved baseline changes.
		 */
		#bindBridgeReview() {
			const card = document.querySelector( '.aafm-bridge-review' );
			if ( ! card ) {
				return;
			}
			const status = card.querySelector( '.aafm-bridge-review-status' );
			card.querySelectorAll( '.aafm-bridge-mark-reviewed' ).forEach( ( btn ) => {
				btn.addEventListener( 'click', async () => {
					const key = btn.dataset.bridgePlugin ?? '';
					const name = btn.dataset.bridgeName ?? '';
					const tools = card.querySelectorAll( `.aafm-bridge-review-block[data-bridge-plugin="${ CSS.escape( key ) }"] li` ).length;
					// The slugs this card listed: the server marks only these, so a tool added since the page
					// loaded stays new.
					const blocks = 'AAFM-ALL:' === key ? '.aafm-bridge-review-block' : `.aafm-bridge-review-block[data-bridge-plugin="${ CSS.escape( key ) }"]`;
					const slugs = Array.from( card.querySelectorAll( `${ blocks } li > code` ), ( code ) => code.textContent );
					status.textContent = this.#t( 'bridgeWorking', 'Working…' );
					btn.disabled = true;
					const json = await this.#post( 'aafm_bridge_mark_reviewed', { plugin: key, 'slugs[]': slugs } );
					btn.disabled = false;
					if ( ! json?.success ) {
						status.textContent = json?.data?.message ?? this.#t( 'errorSaving', 'Error saving' );
						this.#focusAfterReview( btn, card );
						return;
					}
					let done = this.#t( 'bridgeReviewedAll', 'All new tools marked as reviewed.' );
					if ( 'AAFM-ALL:' !== key ) {
						done = 1 === tools
							? this.#format( this.#t( 'bridgeReviewedOne', '1 tool from %s marked as reviewed.' ), name )
							: this.#format( this.#t( 'bridgeReviewed', '%1$s tools from %2$s marked as reviewed.' ), tools, name );
					}
					status.textContent = `${ done }${ this.#bridgeReviewBlockDone( key, card ) }`;
					this.#focusAfterReview( btn, card );
				} );
			} );
		}

		/**
		 * Allow only read tools: set one plugin's tools to its reads. Unlike the bulk buttons this saves
		 * on the spot, so it always asks first, and the plugin's card then shows what was stored. Only
		 * that card is marked clean: an unsaved edit anywhere else on the tab keeps its dot.
		 */
		#bindBridgeStarter() {
			document.querySelectorAll( '.aafm-bridge-starter' ).forEach( ( btn ) => {
				btn.addEventListener( 'click', async () => {
					const key = btn.dataset.bridgePlugin ?? '';
					const name = btn.dataset.bridgeName ?? '';
					const groupCard = document.querySelector( `#aafm-bridge-form details[data-bridge-plugin="${ CSS.escape( key ) }"]` );
					if ( ! groupCard ) {
						return;
					}
					const card = document.querySelector( '.aafm-bridge-review' );
					const status =
						btn.closest( '.aafm-bridge-review' )?.querySelector( '.aafm-bridge-review-status' ) ??
						document.querySelector( '#aafm-bridge-form .aafm-save-status' );
					const { on, off, removed } = this.#bridgeStarterCounts( groupCard );
					if ( 0 === on && 0 === off && 0 === removed ) {
						const noop = groupCard.querySelector( '.aafm-ability-row[data-risk="read"]' )
							? this.#t( 'bridgeStarterNoop', 'Nothing to change: %s already allows only its read tools.' )
							: this.#t( 'bridgeStarterNoopNoReads', 'Nothing to change: %s labels none of its tools as read-only, and none of them is on.' );
						status.textContent = this.#format( noop, name );
						return;
					}
					if ( ! window.confirm( this.#bridgeStarterConfirm( on, off, removed, name ) ) ) {
						return;
					}
					const unavailable = Number( groupCard.dataset.bridgeUnavailable ?? 0 );
					status.textContent = this.#t( 'bridgeWorking', 'Working…' );
					btn.disabled = true;
					// The tools this card shows, locked rows included (they have no input); the server acts on
					// these only and leaves later arrivals alone.
					const slugs = Array.from( groupCard.querySelectorAll( '.aafm-ability-row[data-slug]' ), ( row ) => row.dataset.slug );
					const json = await this.#post( 'aafm_bridge_read_only_starter', { plugin: key, 'slugs[]': slugs } );
					btn.disabled = false;
					if ( ! json?.success ) {
						status.textContent = json?.data?.message ?? this.#t( 'errorSaving', 'Error saving' );
						this.#focusAfterReview( btn, card );
						return;
					}
					const { enabled = [], disabled = [], reviewed = false, message = '' } = json.data;
					groupCard.querySelectorAll( 'input[name="bridged_abilities[]"]' ).forEach( ( box ) => {
						box.checked = enabled.includes( box.value );
					} );
					groupCard.querySelectorAll( '.aafm-bridge-confirm' ).forEach( ( strip ) => {
						strip.hidden = true;
					} );
					groupCard.querySelectorAll( '[data-aafm-stored-on]' ).forEach( ( row ) => {
						delete row.dataset.aafmStoredOn;
					} );
					delete groupCard.dataset.bridgeUnavailable;
					this.#markClean( groupCard );
					const lines = [ message, this.#format( this.#t( 'bridgeStarterTurnedOff', 'Tools turned off: %s.' ), Math.max( 0, disabled.length - removed ) ) ];
					if ( removed > 0 ) {
						lines.push( this.#format( this.#t( 'bridgeStarterRemovedLine', 'Saved selections removed: %s.' ), removed ) );
					}
					if ( unavailable > 0 ) {
						lines.push( this.#t( 'bridgeStarterReload', 'Reload the page to update the Unavailable group.' ) );
					}
					status.textContent = lines.join( ' ' );
					const left = card && reviewed ? this.#bridgeReviewBlockDone( key, card ) : '';
					const cardStatus = card?.querySelector( '.aafm-bridge-review-status' );
					if ( left && cardStatus ) {
						cardStatus.textContent = `${ cardStatus.textContent }${ left }`.trim();
					}
					this.#focusAfterReview( btn, card );
				} );
			} );
		}

		/**
		 * What the starter would change in storage, from what the page was loaded or last saved with.
		 *
		 * @param {Element} groupCard One plugin's card.
		 * @return {{on:number,off:number,removed:number}} Read tools to turn on, other tools to turn off,
		 *     and stored selections that are not on now: held off by read-only mode, or not registered
		 *     (those rows sit in the Unavailable group, so the card carries their count).
		 */
		#bridgeStarterCounts( groupCard ) {
			const saved = ( box ) => box.dataset.aafmSaved ?? this.#controlValue( box );
			const boxes = Array.from( groupCard.querySelectorAll( '.aafm-ability-row input[name="bridged_abilities[]"]' ) );
			const isRead = ( box ) => 'read' === box.closest( '.aafm-ability-row' ).dataset.risk;
			return {
				on: boxes.filter( ( box ) => isRead( box ) && '0' === saved( box ) ).length,
				off: boxes.filter( ( box ) => ! isRead( box ) && '1' === saved( box ) ).length,
				removed:
					groupCard.querySelectorAll( '[data-aafm-stored-on]' ).length +
					Number( groupCard.dataset.bridgeUnavailable ?? 0 ),
			};
		}

		/**
		 * The starter's confirm text. Called only when at least one count is above zero.
		 *
		 * @param {number} on      Read tools to turn on.
		 * @param {number} off     Other tools to turn off.
		 * @param {number} removed Stored selections to remove, for tools that are not on now.
		 * @param {string} name    Plugin name.
		 * @return {string} The sentence to confirm.
		 */
		#bridgeStarterConfirm( on, off, removed, name ) {
			if ( 0 === on && 0 === off ) {
				return 1 === removed
					? this.#format( this.#t( 'bridgeStarterRemovedOne', 'This removes 1 saved selection from %s, for a tool that is not on now, so it will not come back on.' ), name )
					: this.#format( this.#t( 'bridgeStarterRemoved', 'This removes %1$s saved selections from %2$s, for tools that are not on now, so they will not come back on.' ), removed, name );
			}
			const parts = [];
			if ( 0 === on ) {
				parts.push(
					1 === off
						? this.#format( this.#t( 'bridgeStarterOffOnlyOne', 'This turns off 1 tool from %s and turns on none.' ), name )
						: this.#format( this.#t( 'bridgeStarterOffOnly', 'This turns off %1$s tools from %2$s and turns on none.' ), off, name )
				);
			} else {
				parts.push(
					1 === on
						? this.#format( this.#t( 'bridgeStarterOnOne', 'This turns on 1 read tool from %s.' ), name )
						: this.#format( this.#t( 'bridgeStarterOn', 'This turns on %1$s read tools from %2$s.' ), on, name )
				);
				if ( off > 0 ) {
					parts.push(
						1 === off
							? this.#t( 'bridgeStarterAlsoOffOne', 'It also turns off 1 of its tools that is on now.' )
							: this.#format( this.#t( 'bridgeStarterAlsoOff', 'It also turns off %s of its tools that are on now.' ), off )
					);
				}
			}
			if ( removed > 0 ) {
				parts.push(
					1 === removed
						? this.#t( 'bridgeStarterOneRemoved', 'It also removes 1 saved selection for a tool that is not on now, so it will not come back on.' )
						: this.#format( this.#t( 'bridgeStarterAlsoRemoved', 'It also removes %s saved selections for tools that are not on now, so they will not come back on.' ), removed )
				);
			}
			return parts.join( ' ' );
		}

		/**
		 * Take a finished plugin's block (or every block) out of the review card. The card itself stays
		 * until the next page load, so focus and the status line have somewhere to live.
		 *
		 * @param {string}  key  Group key, or the every-tool key.
		 * @param {Element} card The review card.
		 * @return {string} Text to add to the status line when nothing is left, otherwise ''.
		 */
		#bridgeReviewBlockDone( key, card ) {
			const selector = 'AAFM-ALL:' === key ? '.aafm-bridge-review-block' : `.aafm-bridge-review-block[data-bridge-plugin="${ CSS.escape( key ) }"]`;
			card.querySelectorAll( selector ).forEach( ( block ) => block.remove() );
			if ( card.querySelector( '.aafm-bridge-review-block' ) ) {
				return '';
			}
			card.querySelector( '.aafm-bridge-review-all' )?.remove();
			return ` ${ this.#t( 'bridgeNothingLeft', 'Nothing left to review.' ) }`;
		}

		/**
		 * Return focus after a review action, which may have removed the button that started it.
		 *
		 * @param {HTMLButtonElement} btn  The activating button.
		 * @param {Element|null}      card The review card, when the tab has one.
		 */
		#focusAfterReview( btn, card ) {
			if ( btn.isConnected ) {
				btn.focus();
				return;
			}
			const next = card?.querySelector( '.aafm-bridge-review-block button' );
			if ( next ) {
				next.focus();
				return;
			}
			const heading = card?.querySelector( 'h2' );
			heading?.setAttribute( 'tabindex', '-1' );
			heading?.focus();
		}

		/**
		 * The Abilities tab's one Save.
		 *
		 * One request, aafm_save_abilities_page, carries every section the user changed
		 * (enabled abilities, exposed content types, post/user/term meta key pairs) and only
		 * those; the server answers with one result per section. A section is "dirty" when its
		 * live controls no longer serialize to its snapshot, so dirty is recomputed from the
		 * controls (bind time, pageshow, submit, beforeunload, and every input/change/click on
		 * the form) rather than tracked from events: a browser that restores edited values
		 * without firing any event still reads as unsaved. All text reaches the DOM through
		 * textContent. The Integrations tab keeps its own save (#bindSaveIntegrations).
		 */
		#bindSaveAbilities() {
			const form = document.querySelector( '#aafm-abilities-form' );
			const bar = form?.querySelector( '.aafm-savebar' );
			const pill = bar?.querySelector( '.aafm-pill' );
			const barStatus = bar?.querySelector( '.aafm-save-status' );
			if ( ! pill || ! barStatus ) {
				return;
			}

			// Section key -> its root, its controls and the keys of its result `data`, in the order
			// the server writes them (gates before doors). A section with no root on this page (the
			// post types card when no custom type is eligible) does not exist here, so it is never
			// serialized and never sent.
			const defs = [
				{ key: 'meta_keys', root: form.querySelector( '[data-aafm-section="meta_keys"]' ), pair: [ 'aafm_meta_keys', 'aafm_deny_meta_keys' ], dataKeys: [ 'meta_keys', 'deny_meta_keys' ], label: [ 'sectionMetaKeys', 'Exposed meta keys' ] },
				{ key: 'user_meta_keys', root: form.querySelector( '[data-aafm-section="user_meta_keys"]' ), pair: [ 'aafm_exposed_user_meta_keys', 'aafm_denied_user_meta_keys' ], dataKeys: [ 'exposed_user_meta_keys', 'denied_user_meta_keys' ], label: [ 'sectionUserKeys', 'Exposed user meta keys' ] },
				{ key: 'term_meta_keys', root: form.querySelector( '[data-aafm-section="term_meta_keys"]' ), pair: [ 'aafm_exposed_term_meta_keys', 'aafm_denied_term_meta_keys' ], dataKeys: [ 'exposed_term_meta_keys', 'denied_term_meta_keys' ], label: [ 'sectionTermKeys', 'Exposed term meta keys' ] },
				{ key: 'post_types', root: form.querySelector( '[data-aafm-section="post_types"]' ), checks: 'aafm_post_types[]', dataKeys: [ 'post_types' ], label: [ 'sectionPostTypes', 'Exposed content types' ] },
				{ key: 'abilities', root: form, checks: 'aafm_abilities[]', dataKeys: [ 'enabled' ], label: [ 'sectionAbilities', 'Enabled abilities' ] },
			].filter( ( d ) => d.root );
			const byKey = Object.fromEntries( defs.map( ( d ) => [ d.key, d ] ) );

			const norm = ( text ) => text.split( /\r\n|\r|\n/ ).map( ( l ) => l.trim() ).filter( Boolean );
			const asList = ( v ) => ( Array.isArray( v ) ? v : Object.values( v ?? {} ) );
			// Controls as values: a pair is its two textarea strings, anything else the checked
			// values. `live` reads what the user sees, otherwise what PHP rendered.
			const read = ( d, live ) =>
				d.pair
					? d.pair.map( ( n ) => {
							const t = d.root.querySelector( `textarea[name="${ n }"]` );
							return live ? t.value : t.defaultValue;
					  } )
					: [ ...d.root.querySelectorAll( `input[name="${ d.checks }"]` ) ]
							.filter( ( b ) => ( live ? b.checked : b.defaultChecked ) )
							.map( ( b ) => b.value );
			// The one comparison form, for the dirty check and every snapshot.
			const ser = ( d, values ) =>
				d.pair
					? JSON.stringify( values.map( ( t ) => norm( t ).join( '\n' ) ) )
					: [ ...values ].sort().join( '\n' );
			const serialize = ( d ) => ser( d, read( d, true ) );
			// A stored list as a textarea shows it after a reload: `*` first, then the rest.
			const asText = ( list ) =>
				( list.includes( '*' ) ? [ '*', ...list.filter( ( v ) => '*' !== v ) ] : list ).join( '\n' );
			// The abilities section is the whole form and has no result line of its own.
			const lineOf = ( d ) => ( d.root === form ? null : d.root.querySelector( '.aafm-section-result' ) );
			const setLine = ( line, text = '', cls = '' ) => {
				line.textContent = text;
				line.classList.remove( 'is-ok', 'is-error' );
				if ( cls ) {
					line.classList.add( cls );
				}
				line.hidden = '' === text;
			};
			const setBar = ( text, isError = false ) => {
				barStatus.textContent = text;
				barStatus.classList.toggle( 'is-error', isError );
			};

			const snapshot = Object.fromEntries( defs.map( ( d ) => [ d.key, ser( d, read( d, false ) ) ] ) );
			const dirty = {};

			const recompute = () => {
				let any = false;
				defs.forEach( ( d ) => {
					const now = serialize( d ) !== snapshot[ d.key ];
					if ( now !== ( dirty[ d.key ] ?? false ) ) {
						dirty[ d.key ] = now;
						const line = lineOf( d );
						// Back to clean clears whatever the card showed; a new edit clears a
						// success line but keeps an error until the next result.
						if ( line && ( ! now || line.classList.contains( 'is-ok' ) ) ) {
							setLine( line );
						}
					}
					any = any || now;
				} );
				if ( any !== this.#abilitiesDirty ) {
					this.#abilitiesDirty = any;
					pill.hidden = ! any;
					if ( any || barStatus.classList.contains( 'is-error' ) ) {
						setBar( '' );
					}
				}
			};

			// "Exposed meta keys (Content) and Exposed user meta keys (Users)" joiner. A language tag the engine rejects
			// (WordPress can emit one such as pt-PT-ao90) falls back to the default locale, then
			// to a plain comma list.
			const joinList = ( items ) => {
				try {
					return new Intl.ListFormat( document.documentElement.lang || undefined, { type: 'conjunction' } ).format( items );
				} catch {
					// Fall through to the default locale.
				}
				try {
					return new Intl.ListFormat( undefined, { type: 'conjunction' } ).format( items );
				} catch {
					return items.join( ', ' );
				}
			};
			const labelOf = ( d ) => {
				const label = this.#t( d.label[ 0 ], d.label[ 1 ] );
				const tab = d.root.closest( '.aafm-subject-panel' )?.dataset.subjectLabel;
				return tab ? this.#format( this.#t( 'sectionInTab', '%1$s (%2$s)' ), label, tab ) : label;
			};

			// One literal append per field name, so a missing field fails a test, not a user.
			const appendSection = ( body, d ) => {
				const [ a, b ] = d.pair ? read( d, true ) : [ '', '' ];
				body.append( 'aafm_sections[]', d.key );
				switch ( d.key ) {
					case 'abilities':
						body.append( 'aafm_abilities[]', '' );
						read( d, true ).forEach( ( v ) => body.append( 'aafm_abilities[]', v ) );
						// The scope (the core subjects this tab owns) lets the server keep every
						// off-tab ability, such as enabled integration abilities, as stored.
						form.querySelectorAll( 'input[name="aafm_scope[]"]' ).forEach( ( i ) => body.append( 'aafm_scope[]', i.value ) );
						break;
					case 'post_types':
						body.append( 'aafm_post_types[]', '' );
						read( d, true ).forEach( ( v ) => body.append( 'aafm_post_types[]', v ) );
						break;
					case 'meta_keys':
						body.append( 'aafm_meta_keys', a );
						body.append( 'aafm_deny_meta_keys', b );
						break;
					case 'user_meta_keys':
						body.append( 'aafm_exposed_user_meta_keys', a );
						body.append( 'aafm_denied_user_meta_keys', b );
						break;
					case 'term_meta_keys':
						body.append( 'aafm_exposed_term_meta_keys', a );
						body.append( 'aafm_denied_term_meta_keys', b );
						break;
				}
			};

			// Apply the server's answer. `sent` maps each sent key to what it carried.
			const applyResults = ( results, sent ) => {
				const failed = [];
				const lines = [];
				let abilitiesMessage = '';
				let newerEdits = false;
				Object.entries( sent ).forEach( ( [ key, was ] ) => {
					const d = byKey[ key ];
					const r = results[ key ];
					if ( true === r?.ok ) {
						const stored = d.dataKeys.map( ( k ) => asList( r.data?.[ k ] ) );
						if ( serialize( d ) === was.ser ) {
							// Not edited during the request: show what the server stored, which
							// can differ from what was typed (a dropped key leaves the list).
							if ( d.pair ) {
								d.pair.forEach( ( n, i ) => {
									d.root.querySelector( `textarea[name="${ n }"]` ).value = asText( stored[ i ] );
								} );
							} else {
								d.root.querySelectorAll( `input[name="${ d.checks }"]` ).forEach( ( b ) => {
									b.checked = stored[ 0 ].includes( b.value );
								} );
							}
							snapshot[ key ] = serialize( d );
							const cleaned = was.entries.some( ( list, i ) => list.some( ( v ) => ! stored[ i ].includes( v ) ) );
							lines.push( [ d, cleaned ? this.#t( 'savedCleaned', 'Saved. Some entries were not accepted and were removed from the list.' ) : this.#t( 'saved', 'Saved' ), 'is-ok' ] );
						} else {
							// Edited during the request: leave the controls alone and keep the
							// section dirty against what the server stored. Only boxes on this
							// page count (off-scope and locked names have no checkbox here).
							snapshot[ key ] = d.pair
								? ser( d, stored.map( asText ) )
								: ser( d, [ ...d.root.querySelectorAll( `input[name="${ d.checks }"]` ) ].map( ( b ) => b.value ).filter( ( v ) => stored[ 0 ].includes( v ) ) );
							newerEdits = true;
							lines.push( [ d, '', '' ] );
						}
						if ( 'abilities' === key ) {
							this.#refreshLocalCounts( form, stored[ 0 ] );
							const statTotal = document.querySelector( '.aafm-stat-enabled-num' );
							if ( statTotal && undefined !== r.data?.ability_enabled_total ) {
								statTotal.textContent = String( r.data.ability_enabled_total );
							}
						}
						return;
					}
					// Failed, held, incomplete or missing: nothing was written for a check list,
					// but a meta pair may have landed partway (stage 2 or 3), so it stays dirty
					// until a later ok result rewrites its snapshot.
					if ( d.pair ) {
						snapshot[ key ] = null;
					}
					const message = 'string' === typeof r?.message ? r.message : '';
					failed.push( labelOf( d ) );
					if ( 'abilities' === key ) {
						abilitiesMessage = message;
					}
					lines.push( [ d, message ? this.#format( this.#t( 'notSavedSection', 'Not saved: %s' ), message ) : this.#t( 'notSavedSectionGeneric', 'Not saved. Your changes are still here.' ), 'is-error' ] );
				} );

				// Recompute first, so a "Saved" line written below is not cleared by the same
				// response's snapshot change.
				recompute();
				lines.forEach( ( [ d, text, cls ] ) => {
					const line = lineOf( d );
					if ( line ) {
						setLine( line, text, cls );
					}
				} );

				if ( 0 === failed.length ) {
					setBar( this.#abilitiesDirty ? this.#t( 'savedWithNewerEdits', 'Saved. Changes you made while saving are not saved yet.' ) : this.#t( 'saved', 'Saved' ) );
					return;
				}
				const everythingElse = failed.length < Object.keys( sent ).length && ! newerEdits;
				const summary = this.#format(
					everythingElse ? this.#t( 'notSavedSome', 'Not saved: %s. Everything else was saved.' ) : this.#t( 'notSavedAll', 'Not saved: %s.' ),
					joinList( failed )
				);
				setBar( abilitiesMessage ? `${ summary } ${ abilitiesMessage }` : summary, true );
			};

			let inFlight = false;
			form.addEventListener( 'submit', async ( e ) => {
				e.preventDefault();
				if ( inFlight ) {
					return;
				}
				recompute();
				if ( ! this.#abilitiesDirty ) {
					setBar( this.#t( 'noChangesToSave', 'No changes to save.' ) );
					return;
				}

				const body = new URLSearchParams();
				body.append( 'action', 'aafm_save_abilities_page' );
				body.append( 'nonce', this.#nonce );
				const sent = {};
				defs.filter( ( d ) => dirty[ d.key ] ).forEach( ( d ) => {
					appendSection( body, d );
					const values = read( d, true );
					sent[ d.key ] = { ser: serialize( d ), entries: d.pair ? values.map( norm ) : [ values ] };
				} );

				setBar( this.#t( 'saving', 'Saving…' ) );
				inFlight = true;
				// A network failure or a body that is not JSON leaves json undefined.
				const json = await this.#postBody( body );
				inFlight = false;

				// -1 is core's nonce refusal and 0 a logged-out session; both are what an admin
				// gets from a tab left open overnight, and a reload fixes both.
				if ( -1 === json || 0 === json ) {
					setBar( this.#t( 'saveExpired', 'Could not save because this page has expired. Copy any unsaved changes, reload the page, and save again.' ), true );
				} else if ( json?.data?.sections && 'object' === typeof json.data.sections ) {
					applyResults( json.data.sections, sent );
				} else if ( 'string' === typeof json?.data?.message ) {
					setBar( json.data.message, true );
				} else {
					setBar( this.#t( 'saveNetworkError', 'Could not save. Check your connection and try again. Your changes are still on the page.' ), true );
				}
			} );

			recompute();
			[ 'input', 'change', 'click' ].forEach( ( ev ) => form.addEventListener( ev, recompute ) );
			window.addEventListener( 'pageshow', recompute );
			window.addEventListener( 'beforeunload', ( e ) => {
				recompute();
				if ( this.#abilitiesDirty ) {
					e.preventDefault();
					e.returnValue = true;
				}
			} );
		}

		#bindSaveSettings() {
			const proxyMode = document.getElementById( 'aafm-proxy-mode' );
			const proxyCustom = document.querySelector( '.aafm-proxy-custom' );
			proxyMode?.addEventListener( 'change', () => {
				if ( proxyCustom ) {
					proxyCustom.hidden = 'custom' !== proxyMode.value;
				}
			} );
			const form = document.querySelector( '#aafm-settings-form' );
			if ( ! form ) {
				return;
			}
			form.addEventListener( 'submit', async ( e ) => {
				e.preventDefault();
				const status = form.querySelector( '.aafm-save-status' );
				const rate = form.querySelector( 'input[name="aafm_rate_limit_per_min"]' );
				const title = form.querySelector( 'input[name="aafm_max_title_len"]' );
				const retention = form.querySelector(
					'input[name="aafm_log_retention_days"]'
				);
				const draft = form.querySelector( 'input[name="aafm_force_draft"]' );
				const blockGuardStrict = form.querySelector(
					'input[name="aafm_block_guard_strict"]'
				);
				const deleteOnUninstall = form.querySelector(
					'input[name="aafm_delete_data_on_uninstall"]'
				);
				const oauthEnabled = form.querySelector(
					'input[name="aafm_oauth_enabled"]'
				);
				const readOnlyMode = form.querySelector(
					'input[name="aafm_read_only_mode"]'
				);
				const highRiskUnlocked = form.querySelector(
					'input[name="aafm_high_risk_abilities_unlocked"]'
				);
				const undoCapture = form.querySelector( 'input[name="aafm_undo_capture"]' );
				const allowlist = form.querySelector( 'textarea[name="aafm_ip_allowlist"]' );
				const siteBrief = form.querySelector( 'textarea[name="aafm_site_brief"]' );
				const defaultServer = form.querySelector( 'select[name="aafm_default_server_mode"]' );
				const notifyMode = form.querySelector( 'select[name="aafm_notify_mode"]' );
				const notifyEmail = form.querySelector( 'input[name="aafm_notify_email"]' );

				const body = new URLSearchParams();
				body.append( 'action', 'aafm_save_settings' );
				body.append( 'nonce', this.#nonce );
				body.append( 'aafm_rate_limit_per_min', rate?.value ?? '0' );
				body.append( 'aafm_max_title_len', title?.value ?? '0' );
				body.append( 'aafm_log_retention_days', retention?.value ?? '30' );
				// Every checkbox in this form is forwarded the same way: append '1' when checked,
				// omit it when unchecked. The server sanitizer reads an absent field as off, so a
				// checkbox that is left out of the payload is never persisted as on. Leaving any of
				// these out (the pre-fix bug for the OAuth and strict-block toggles) made the
				// server coerce them off on every save, so toggling one on never stuck.
				if ( draft?.checked ) {
					body.append( 'aafm_force_draft', '1' );
				}
				if ( blockGuardStrict?.checked ) {
					body.append( 'aafm_block_guard_strict', '1' );
				}
				if ( deleteOnUninstall?.checked ) {
					body.append( 'aafm_delete_data_on_uninstall', '1' );
				}
				if ( oauthEnabled?.checked ) {
					body.append( 'aafm_oauth_enabled', '1' );
				}
				if ( readOnlyMode?.checked ) {
					body.append( 'aafm_read_only_mode', '1' );
				}
				if ( highRiskUnlocked?.checked ) {
					body.append( 'aafm_high_risk_abilities_unlocked', '1' );
				}
				// Change history: the marker says the control was on the page, because an unchecked box sends nothing.
				if ( undoCapture ) {
					body.append( 'aafm_undo_capture_shown', '1' );
					if ( undoCapture.checked ) {
						body.append( 'aafm_undo_capture', '1' );
					}
				}
				body.append( 'aafm_ip_allowlist', allowlist?.value ?? '' );
				if ( defaultServer ) {
					body.append( 'aafm_default_server_mode', defaultServer.value );
				}
				if ( siteBrief ) {
					body.append( 'aafm_site_brief', siteBrief.value );
				}
				if ( form.querySelector( 'input[name="aafm_oauth_connect_roles_present"]' ) ) {
					body.append( 'aafm_oauth_connect_roles_present', '1' );
					form.querySelectorAll( 'input[name="aafm_oauth_connect_roles[]"]:checked:not(:disabled)' ).forEach( ( box ) => {
						body.append( 'aafm_oauth_connect_roles[]', box.value );
					} );
				}
				// Backup gate: the marker says the card was on the page, because an unchecked box sends nothing.
				if ( form.querySelector( 'input[name="aafm_backup_gate_present"]' ) ) {
					body.append( 'aafm_backup_gate_present', '1' );
					[ 'aafm_backup_gate', 'aafm_backup_gate_accept_remote', 'aafm_backup_gate_accept_size' ].forEach( ( name ) => {
						if ( form.querySelector( `input[name="${ name }"]` )?.checked ) {
							body.append( name, '1' );
						}
					} );
					form.querySelectorAll( 'input[name="aafm_backup_gate_abilities[]"]:checked' ).forEach( ( box ) => {
						body.append( 'aafm_backup_gate_abilities[]', box.value );
					} );
				}
				if ( proxyMode ) {
					body.append( 'aafm_proxy_mode', proxyMode.value );
					body.append( 'aafm_proxy_header', form.querySelector( 'select[name="aafm_proxy_header"]' )?.value ?? '' );
					body.append( 'aafm_proxy_ranges', form.querySelector( 'textarea[name="aafm_proxy_ranges"]' )?.value ?? '' );
				}
				if ( notifyMode ) {
					body.append( 'aafm_notify_mode', notifyMode.value );
					body.append( 'aafm_notify_email', notifyEmail?.value ?? '' );
					form.querySelectorAll( 'input[type="checkbox"][name^="aafm_notify_"]:checked' ).forEach( ( box ) => {
						body.append( box.name, '1' );
					} );
				}

				const sent = this.#snapshot( form );
				if ( status ) {
					status.textContent = this.#t( 'saving', 'Saving…' );
				}
				const json = ( await this.#postBody( body ) ) ?? { success: false };
				if ( status ) {
					if ( ! json?.success ) {
						// A rejected save never wrote anything, so the generic line is right for it.
						// The exception is a server message: the governance switches report a change
						// that did not take (a stale persistent object cache) after every other
						// setting was stored, and that message names the switch and the remedy.
						status.textContent =
							json?.data?.message ??
							this.#t(
								'settingsNotSaved',
								'Could not save. Your previous settings are still in effect.'
							);
					} else {
						const serverState = form.querySelector( '#aafm-default-server-state' );
						if ( serverState && 'string' === typeof json.data?.aafm_default_server_state ) {
							serverState.textContent = json.data.aafm_default_server_state;
						}
						if ( siteBrief && 'string' === typeof json.data?.aafm_site_brief ) {
							this.#applyServerValue( sent, siteBrief, json.data.aafm_site_brief ); // Show what was actually kept.
						}
						const dropped = Number( json.data?.aafm_ip_dropped ?? 0 );
						const kept = Array.isArray( json.data?.aafm_ip_allowlist )
							? json.data.aafm_ip_allowlist.length
							: 0;
						if ( dropped > 0 && kept === 0 ) {
							// Every line was invalid: the list is now empty, which means allow-all.
							status.textContent = this.#t(
								'allowlistEmptied',
								'Saved, but every line was dropped as invalid. The allowlist is now empty, so connections from anywhere are allowed.'
							);
						} else if ( dropped > 0 ) {
							status.textContent = this.#format(
								this.#t(
									'allowlistDropped',
									'Saved. Dropped %d line(s) that were not a valid IP or range. Check the allowlist.'
								),
								dropped
							);
						} else {
							status.textContent = this.#t( 'saved', 'Saved' );
						}
						if ( json.data?.warning ) {
							status.textContent = `${ status.textContent } ${ json.data.warning }`;
						}
					}
				}
				// Reflect the cleaned allowlist so any dropped (invalid) lines visibly disappear.
				// Assigned via .value (never innerHTML), so the server echo is never an HTML sink.
				if ( json?.success && allowlist && typeof json.data?.aafm_ip_allowlist_text === 'string' ) {
					this.#applyServerValue( sent, allowlist, json.data.aafm_ip_allowlist_text );
				}
				if ( json?.success ) {
					this.#markClean( form, sent );
				}
			} );
		}

		#bindMetaChips() {
			const root = document.querySelector( '#aafm-meta-keys-form' );
			if ( ! root ) {
				return;
			}
			const textarea = root.querySelector( 'textarea[name="aafm_meta_keys"]' );
			root.querySelectorAll( '.aafm-meta-chip' ).forEach( ( chip ) => {
				chip.addEventListener( 'click', () => {
					const key = chip.dataset.key ?? '';
					if ( ! key || ! textarea ) {
						return;
					}
					const lines = textarea.value
						.split( '\n' )
						.map( ( l ) => l.trim() )
						.filter( Boolean );
					if ( ! lines.includes( key ) ) {
						textarea.value = (
							textarea.value.replace( /\n+$/, '' ) +
							'\n' +
							key
						).replace( /^\n/, '' );
					}
				} );
			} );
		}

		#bindCreateUser() {
			const btn = document.querySelector( '#aafm-create-user' );
			if ( ! btn ) {
				return;
			}
			btn.addEventListener( 'click', async () => {
				const login = document.querySelector( '#aafm-agent-login' )?.value ?? '';
				const status = document.querySelector( '.aafm-user-status' );
				if ( status ) {
					status.textContent = this.#t( 'creating', 'Creating…' );
				}
				const json = await this.#post( 'aafm_create_agent_user', { login } );
				if ( ! status ) {
					return;
				}
				// Reset to plain text each attempt; a prior run may have appended an Edit link.
				status.textContent = '';
				if ( json?.success ) {
					status.textContent = this.#format(
						this.#t(
							'userCreated',
							'Created user #%d. Now create its Application Password under Users → Profile.'
						),
						json.data.user_id
					);
					// Point the already-rendered App-Password snippets at the login just
					// created, so a config copied in this same session (no reload) names the
					// real account rather than the seed the server printed at page load.
					this.#retargetSnippetLogin( json.data.login ?? '' );
				} else {
					// On a duplicate username the server returns the existing user's edit URL;
					// show the friendly message plus a real "Edit user" link built via the DOM
					// (textContent + href only - never innerHTML), so nothing untrusted is parsed.
					status.textContent = json?.data?.message ?? this.#t( 'errorUnknown', 'unknown' );
					const editUrl = json?.data?.edit_url;
					if ( editUrl ) {
						const link = document.createElement( 'a' );
						link.href = editUrl;
						link.textContent = this.#t( 'editUser', 'Edit user' );
						status.append( ' ', link );
					}
				}
			} );
		}

		#bindTestConnection() {
			const btn = document.querySelector( '#aafm-test-connection' );
			if ( ! btn ) {
				return;
			}
			btn.addEventListener( 'click', async () => {
				const status = document.querySelector( '.aafm-test-status' );
				if ( status ) {
					status.textContent = this.#t( 'checking', 'Checking…' );
				}
				const json = await this.#post( 'aafm_test_connection' );
				if ( ! status ) {
					return;
				}
				if ( json?.success && json.data.redirected ) {
					status.textContent = this.#t(
						'connectionRedirected',
						'The endpoint redirected, so the test stopped before sending your login anywhere else. Run "Check my connection" to see where it goes.'
					);
				} else if ( json?.success && json.data.reachable ) {
					status.textContent = this.#format(
						this.#t(
							'connectionOk',
							'Reachable (HTTP %1$s): %2$s tool(s) in your admin view.'
						),
						json.data.http_code,
						json.data.admin_tool_count
					);
				} else if ( json?.success ) {
					status.textContent = this.#format(
						this.#t(
							'connectionNoTools',
							'Endpoint answered HTTP %s but did not return a tool list.'
						),
						json.data.http_code
					);
				} else {
					status.textContent = this.#format(
						this.#t( 'errorWithMessage', 'Error: %s' ),
						json?.data?.message ?? this.#t( 'errorUnknown', 'unknown' )
					);
				}
				if ( json?.success && json.data.cookies_skipped ) {
					status.append(
						' ',
						this.#t(
							'connectionNoLogin',
							'The endpoint is on a different address, so this test ran without your login.'
						)
					);
				}
			} );
		}

		/**
		 * Needs review: Publish and Discard buttons on the Dashboard card. The server re-checks
		 * everything; a refused or stale click shows its message on the row.
		 */
		#bindReviewInbox() {
			const card = document.querySelector( '#aafm-review-inbox' );
			if ( ! card ) {
				return;
			}
			card.addEventListener( 'click', async ( event ) => {
				const btn = event.target.closest( '[data-review-action]' );
				const row = btn?.closest( '[data-post-id]' );
				if ( ! btn || ! row ) {
					return;
				}
				const action = btn.dataset.reviewAction;
				if (
					'discard' === action &&
					! window.confirm( this.#t( 'reviewDiscardConfirm', 'Move this item to the Trash?' ) )
				) {
					return;
				}
				const status = row.querySelector( '.aafm-review-status' );
				const buttons = row.querySelectorAll( 'button' );
				buttons.forEach( ( b ) => {
					b.disabled = true;
				} );
				const json = await this.#post(
					'publish' === action ? 'aafm_review_publish' : 'aafm_review_discard',
					{ post_id: row.dataset.postId }
				);
				if ( json?.success ) {
					row.remove();
					if ( ! card.querySelector( '[data-post-id]' ) ) {
						window.location.reload();
					}
					return;
				}
				status.textContent =
					json?.data?.message ?? this.#t( 'reviewFailed', 'That did not work. Reload the page and try again.' );
				buttons.forEach( ( b ) => {
					b.disabled = false;
				} );
			} );
		}

		/**
		 * Changes tab: Revert, Revert all, Clear history and the upgrade notice's Dismiss. The server re-checks
		 * everything at click time; every answer is set with textContent, and focus returns to the button.
		 */
		#bindChanges() {
			const dismiss = document.querySelector( '#aafm-undo-notice-dismiss' );
			dismiss?.addEventListener( 'click', async () => {
				dismiss.disabled = true;
				const json = await this.#post( 'aafm_undo_dismiss_notice' );
				if ( json?.success ) {
					document.querySelector( '#aafm-undo-notice' )?.remove();
					// The button is gone, so focus goes to the page heading instead of dropping to the body.
					const heading = document.querySelector( '.aafm-page-head h1' );
					if ( heading ) {
						heading.tabIndex = -1;
						heading.focus();
					}
					return;
				}
				dismiss.disabled = false;
				let note = document.querySelector( '#aafm-undo-notice-error' );
				if ( ! note ) {
					note = document.createElement( 'span' );
					note.id = 'aafm-undo-notice-error';
					note.setAttribute( 'role', 'alert' );
					dismiss.after( note );
				}
				note.textContent = ` ${ json?.data?.message ?? this.#t( 'reviewFailed', 'That did not work. Reload the page and try again.' ) }`;
				dismiss.focus();
			} );

			const card = document.querySelector( '#aafm-changes-card' );
			if ( ! card ) {
				return;
			}
			const show = ( cell, text ) => {
				const line = cell?.querySelector( '.aafm-changes-status' );
				if ( line ) {
					line.textContent = text;
				}
			};
			const run = async ( btn, action, data, onDone ) => {
				const cell = btn.closest( 'td' ) ?? btn.parentElement;
				btn.disabled = true;
				show( cell, this.#t( 'undoWorking', 'Working...' ) );
				const json = await this.#post( action, data );
				btn.disabled = false;
				if ( json?.success ) {
					onDone( json.data, cell );
				} else {
					show( cell, json?.data?.message ?? this.#t( 'reviewFailed', 'That did not work. Reload the page and try again.' ) );
				}
				// Focus stays on the control; when the answer removed it, the status line takes it.
				if ( btn.isConnected ) {
					btn.focus();
				} else {
					const line = cell?.querySelector( '.aafm-changes-status' );
					if ( line ) {
						line.tabIndex = -1;
						line.focus();
					}
				}
			};

			card.addEventListener( 'click', ( event ) => {
				const revert = event.target.closest( '[data-undo-revert]' );
				const group = event.target.closest( '[data-undo-revert-group]' );
				if ( revert ) {
					const fields = revert.dataset.undoFields ?? '';
					if ( ! window.confirm( this.#format( this.#t( 'undoRevertConfirm', 'Revert this change? It will put back %s.' ), fields ) ) ) {
						return;
					}
					run( revert, 'aafm_undo_revert', { change_id: revert.dataset.undoRevert }, ( data, cell ) => {
						const differences = data.differences ?? [];
						show(
							cell,
							differences.length
								? `${ this.#t( 'undoRevertedWithDiff', 'Reverted. WordPress stored these a little differently:' ) } ${ differences.join( ', ' ) }`
								: this.#t( 'undoReverted', 'Reverted.' )
						);
						const pill = cell?.closest( 'tr' )?.querySelector( '.aafm-pill' );
						if ( pill ) {
							pill.className = 'aafm-pill aafm-pill-neutral';
							pill.textContent = this.#t( 'undoPillReverted', 'Reverted' );
						}
						revert.remove();
					} );
				} else if ( group ) {
					if ( ! window.confirm( this.#t( 'undoRevertGroupConfirm', 'Revert every change in this group, newest first?' ) ) ) {
						return;
					}
					run( group, 'aafm_undo_revert_group', { group_id: group.dataset.undoRevertGroup }, ( data, cell ) => {
						const results = data.results ?? [];
						const skipped = results.filter( ( r ) => 'refused' === r.outcome || 'failed' === r.outcome );
						// Members that are done now read as reverted in the opened list.
						results
							.filter( ( r ) => ! skipped.includes( r ) )
							.forEach( ( r ) => {
								const pill = cell?.closest( 'tr' )?.querySelector( `li[data-change-id="${ r.change_id }"] .aafm-pill` );
								if ( pill ) {
									pill.className = 'aafm-pill aafm-pill-neutral';
									pill.textContent = this.#t( 'undoPillReverted', 'Reverted' );
								}
							} );
						if ( ! skipped.length ) {
							show( cell, this.#t( 'undoGroupDone', 'Group reverted. Reload to see the new state.' ) );
							group.remove();
							return;
						}
						// A partial result keeps the button, so the skipped posts can be tried again.
						show(
							cell,
							`${ this.#format( this.#t( 'undoGroupPartial', '%s of the changes were reverted. Not reverted:' ), String( results.length - skipped.length ) ) } ${ skipped.map( ( r ) => `${ r.item || `#${ r.change_id }` } (${ r.message ?? r.reason })` ).join( ' ' ) }`
						);
					} );
				}
			} );

			const clear = card.querySelector( '#aafm-changes-clear' );
			clear?.addEventListener( 'click', () => {
				if ( ! window.confirm( this.#t( 'undoClearConfirm', 'Clear all change history?' ) ) ) {
					return;
				}
				run( clear, 'aafm_undo_clear_history', {}, () => {
					const line = card.querySelector( '#aafm-changes-clear-status' );
					if ( line ) {
						line.textContent = this.#t( 'undoCleared', 'History cleared.' );
					}
					card.querySelector( '.aafm-table-wrap' )?.remove();
					card.querySelector( '.aafm-pager' )?.remove();
					if ( ! card.querySelector( '.aafm-empty-state' ) ) {
						const empty = document.createElement( 'div' );
						empty.className = 'aafm-empty-state';
						empty.textContent = this.#t( 'undoEmpty', 'No changes recorded yet. When an agent edits a post, a term, a custom field or SEO data, the change shows up here.' );
						card.querySelector( '.aafm-changes-clear' )?.before( empty );
					}
				} );
			} );
		}

		/**
		 * Connection Doctor: run the server-side checks and show only what needs attention.
		 * Every string from the server is set with textContent, never as markup.
		 */
		#bindDoctor() {
			const card = document.querySelector( '#aafm-doctor' );
			if ( ! card ) {
				return;
			}
			const runBtn = card.querySelector( '#aafm-doctor-run' );
			const copyBtn = card.querySelector( '#aafm-doctor-copy' );
			const showAll = card.querySelector( '#aafm-doctor-show-all' );
			const status = card.querySelector( '.aafm-doctor-status' );
			const results = card.querySelector( '#aafm-doctor-results' );
			const allGood = card.querySelector( '.aafm-doctor-allgood' );
			const known = [ 'pass', 'warn', 'fail', 'skip' ];
			const dot = { pass: 'd-ok', warn: 'd-warn', fail: 'd-bad', skip: 'd-skip' };
			const statusLabel = {
				pass: this.#t( 'doctorPass', 'Pass' ),
				warn: this.#t( 'doctorWarn', 'Warning' ),
				fail: this.#t( 'doctorFail', 'Fail' ),
				skip: this.#t( 'doctorSkip', 'Could not test' ),
			};
			const whoLabel = {
				you: this.#t( 'doctorWhoYou', 'You can fix this' ),
				host: this.#t( 'doctorWhoHost', 'Your host can fix this' ),
				plugin: this.#t( 'doctorWhoPlugin', 'A security or membership plugin may be the cause' ),
				other: this.#t( 'doctorWhoOther', 'Another plugin on this site may be the cause' ),
			};

			const applyFilter = () => {
				const rows = [ ...results.querySelectorAll( '.aafm-doctor-row' ) ];
				for ( const row of rows ) {
					row.hidden = ! showAll.checked && 'pass' === row.dataset.status;
				}
				allGood.hidden = 0 === rows.length || rows.some( ( row ) => ! row.hidden );
			};

			const renderRow = ( row ) => {
				const state = known.includes( row.status ) ? row.status : 'skip';
				const wrap = document.createElement( 'div' );
				wrap.className = 'aafm-diag-row aafm-doctor-row';
				wrap.dataset.status = state;

				const marker = document.createElement( 'span' );
				marker.className = `dot-lg ${ dot[ state ] }`;

				const body = document.createElement( 'div' );
				const title = document.createElement( 'div' );
				title.className = 'd-title';
				title.textContent = `${ row.label }: ${ statusLabel[ state ] }`;
				body.append( title );

				if ( 'pass' !== state && whoLabel[ row.who ] ) {
					const who = document.createElement( 'div' );
					who.className = 'd-who';
					who.textContent = whoLabel[ row.who ];
					body.append( who );
				}
				const detail = document.createElement( 'div' );
				detail.className = 'd-detail';
				detail.textContent = row.detail ?? '';
				body.append( detail );

				if ( row.fix ) {
					const pre = document.createElement( 'pre' );
					pre.className = 'aafm-doctor-fix';
					pre.textContent = row.fix;
					const copy = document.createElement( 'button' );
					copy.type = 'button';
					copy.className = 'aafm-btn aafm-btn-secondary aafm-btn-sm';
					copy.textContent = this.#t( 'doctorCopySnippet', 'Copy snippet' );
					copy.addEventListener( 'click', async () => {
						try {
							await navigator.clipboard.writeText( row.fix );
							copy.textContent = this.#t( 'copyCopied', 'Copied' );
						} catch {
							copy.textContent = this.#t( 'copyFallback', 'Press Ctrl+C' );
						}
						setTimeout( () => {
							copy.textContent = this.#t( 'doctorCopySnippet', 'Copy snippet' );
						}, 1500 );
					} );
					body.append( pre, copy );
				}

				wrap.append( marker, body );
				return wrap;
			};

			runBtn.addEventListener( 'click', async () => {
				runBtn.disabled = true;
				status.textContent = this.#t( 'checking', 'Checking…' );
				const shown = [ ...results.children ];
				results.setAttribute( 'aria-busy', 'true' );
				results.replaceChildren( ...[ 1, 2, 3 ].map( () => this.#skeleton() ) );
				const json = await this.#post( 'aafm_run_doctor' );
				runBtn.disabled = false;
				results.removeAttribute( 'aria-busy' );
				if ( ! json?.success ) {
					results.replaceChildren( ...shown );
					status.textContent = json?.data?.message ?? this.#t( 'doctorError', 'The check could not run. Reload the page and try again.' );
					return;
				}
				status.textContent = '';
				results.replaceChildren( ...( json.data.rows ?? [] ).map( renderRow ) );
				copyBtn.dataset.copy = json.data.report ?? '';
				copyBtn.hidden = false;
				applyFilter();

				// Keep the diagnostics rail's Authorization header row in step with this run.
				const rail = json.data.rail;
				const railRow = document.querySelector( '.aafm-diag-row[data-check="auth_header"]' );
				if ( rail && railRow ) {
					railRow.querySelector( '.dot-lg' ).className = `dot-lg ${ dot[ rail.status ] ?? 'd-warn' }`;
					railRow.querySelector( '.d-detail' ).textContent = rail.detail ?? '';
				}
				this.#setCimdStatus( json.data.cimd_status );
			} );
			showAll.addEventListener( 'change', applyFilter );
		}

		#bindNotifyTest() {
			const btn = document.querySelector( '#aafm-notify-test' );
			if ( ! btn ) {
				return;
			}
			btn.addEventListener( 'click', async () => {
				const status = document.querySelector( '.aafm-notify-test-status' );
				if ( status ) {
					status.textContent = this.#t( 'saving', 'Saving…' );
				}
				const json = await this.#post( 'aafm_notify_test' );
				if ( status ) {
					status.textContent = json?.data?.message ?? this.#t( 'error', 'Error' );
				}
			} );
		}

		#bindBackupVerify() {
			const btn = document.querySelector( '.aafm-backup-verify-now' );
			if ( ! btn ) {
				return;
			}
			btn.addEventListener( 'click', async () => {
				const status = document.querySelector( '.aafm-backup-verify-status' );
				btn.disabled = true;
				if ( status ) {
					status.textContent = this.#t( 'backupVerifyChecking', 'Checking…' );
				}
				try {
					const json = await this.#post( 'aafm_backup_verify_now' );
					if ( status ) {
						status.textContent = json?.data?.message ?? this.#t( 'backupVerifyFailed', 'The check could not be run. Reload this page and try again.' );
					}
				} finally {
					// Re-enable and hand focus back, so it does not drop to the page body.
					btn.disabled = false;
					btn.focus();
				}
			} );
		}

		#bindClearLog() {
			const btn = document.querySelector( '#aafm-clear-log' );
			if ( ! btn ) {
				return;
			}
			btn.addEventListener( 'click', async () => {
				const status = document.querySelector( '.aafm-clear-status' );
				const json = await this.#post( 'aafm_clear_log' );
				if ( status ) {
					status.textContent = json?.success
						? this.#t( 'cleared', 'Cleared' )
						: this.#t( 'error', 'Error' );
				}
				if ( json?.success ) {
					// Empty the table, reset the count, and collapse the pager to page 1 of 1.
					this.#renderLogRows( [] );
					this.#renderLogCount( 0, json.data?.count_note );
					const wrap = document.querySelector( '#aafm-log-table-wrap' );
					if ( wrap ) {
						wrap.dataset.page = '1';
						wrap.dataset.totalPages = '1';
						this.#updatePager( 1, 1 );
					}
					this.#renderLogSummary( { ok: true, total: 0, success: 0, error: 0, denied: 0, rate: '-', top: [] } );
				}
			} );
		}

		/**
		 * Show the entry count and its note.
		 *
		 * The server sends the note already pluralized for the count.
		 *
		 * @param {number} total How many entries match.
		 * @param {string} note  The server's pluralized note.
		 */
		#renderLogCount( total, note ) {
			const num = document.querySelector( '.aafm-count-num' );
			if ( num ) {
				num.textContent = new Intl.NumberFormat().format( total );
			}
			const noteEl = document.querySelector( '.aafm-count-note' );
			if ( noteEl ) {
				noteEl.textContent = note ?? '';
			}
		}

		/**
		 * Keep the "Export CSV" link's query args in step with the filters the table currently shows,
		 * so a click always exports what the operator is looking at rather than whatever was active
		 * on first page load.
		 *
		 * @param {string}                 filter One of all|started|success|error|denied.
		 * @param {Object<string,string>}  extra  The applied filter values (user, conn, tool, plugin, from, to, q, row).
		 */
		#syncExportLinkFilter( filter, extra = {} ) {
			const link = document.querySelector( '#aafm-export-log' );
			if ( ! link ) {
				return;
			}
			const url = new URL( link.href, window.location.origin );
			[ 'user', 'conn', 'tool', 'plugin', 'from', 'to', 'q', 'row' ].forEach( ( key ) =>
				url.searchParams.delete( key )
			);
			url.searchParams.set( 'filter', filter );
			Object.entries( extra ).forEach( ( [ key, value ] ) =>
				url.searchParams.set( key, value )
			);
			link.href = url.toString();
		}

		/**
		 * The filter row's current input values, empty ones left out. Read only when the viewer applies or resets; every other code path uses the applied copy. The server validates every one.
		 *
		 * @return {Object<string,string>}
		 */
		#logFilterValues() {
			const values = {};
			document
				.querySelectorAll( '.aafm-log-filters [data-filter-key]' )
				.forEach( ( el ) => {
					const value = String( el.value ?? '' ).trim();
					if ( value !== '' ) {
						values[ el.dataset.filterKey ] = value;
					}
				} );
			return values;
		}

		/**
		 * Fill the 7-day summary card from an AJAX payload. textContent only.
		 *
		 * @param {Object} s Summary view from aafm_activity_summary_view().
		 */
		#renderLogSummary( s ) {
			const root = document.querySelector( '#aafm-log-summary' );
			if ( ! root || ! s ) {
				return;
			}
			const fmt = new Intl.NumberFormat();
			const set = ( key, text ) => {
				const el = root.querySelector( `[data-summary="${ key }"]` );
				if ( el ) {
					el.textContent = text;
				}
			};
			// A failed summary query is not "zero calls": show a hyphen and say so.
			const failed = s.ok === false;
			const num = ( value ) => ( failed ? '-' : fmt.format( value ?? 0 ) );
			set( 'total', num( s.total ) );
			set( 'rate', failed ? '-' : s.rate ?? '-' );
			set( 'denied', num( s.denied ) );
			set( 'errors', num( s.error ) );
			const list = root.querySelector( 'ol[data-summary="top"]' );
			if ( list ) {
				list.replaceChildren();
				const top = ! failed && Array.isArray( s.top ) ? s.top : [];
				if ( ! top.length ) {
					const li = document.createElement( 'li' );
					li.textContent = failed
						? this.#t( 'summaryUnavailable', 'Summary unavailable.' )
						: this.#t( 'noCalls', 'No calls in the last 7 days.' );
					list.append( li );
				}
				top.forEach( ( tool ) => {
					const li = document.createElement( 'li' );
					const name = document.createElement( 'code' );
					name.textContent = tool.ability ?? '';
					li.append( name, document.createTextNode( ` ${ fmt.format( tool.count ?? 0 ) }` ) );
					list.append( li );
				} );
			}
		}

		/**
		 * Wire the activity log's filters, status buttons, pager and Live view.
		 *
		 * All server-side: only one page of rows is ever in the DOM, so a filter or a page change
		 * re-queries the aafm_get_log_page action and re-renders the tbody. The table wrapper
		 * (#aafm-log-table-wrap) holds the current page, status filter and total pages as data-*
		 * state; the other filters live in appliedFilters and change only on Apply, Enter or Reset.
		 * Rows are built with the DOM (textContent only), never innerHTML.
		 */
		#bindLogPaginationAndFilters() {
			const LIVE_INTERVAL_MS = 10000;
			const LIVE_MAX_MS = 15 * 60 * 1000;
			const LIVE_MAX_FAILS = 3;

			const wrap = document.querySelector( '#aafm-log-table-wrap' );
			if ( ! wrap ) {
				return;
			}
			const segButtons = document.querySelectorAll(
				'.aafm-activity .aafm-seg-btn[data-filter]'
			);
			const prev = document.querySelector( '.aafm-pager-prev' );
			const next = document.querySelector( '.aafm-pager-next' );

			// In-flight guard: only the newest request may render, so a slow older response can
			// never clobber a newer filter result.
			let loadToken = 0;
			let userLoads = 0;
			let shownRows = [];

			// The filters the table currently shows. Set ONLY on Apply, Enter, Reset and at load (from the
			// server-rendered inputs). Typing in a box changes nothing until then: paging, the Live poll, the
			// status buttons and the export link all read this object, never the live input values
			// (spec 3.7: filters apply on Apply or Enter, never per keystroke).
			let appliedFilters = this.#logFilterValues();

			// Set by the Live block below; load() calls them. No-ops when the page has no Live button.
			let syncLive = () => {};
			let stopLiveForPaging = () => {};

			const setActiveFilterButton = ( filter ) => {
				segButtons.forEach( ( b ) => {
					const on = b.dataset.filter === filter;
					b.classList.toggle( 'is-active', on );
					b.classList.toggle( 'on', on );
					b.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
				} );
			};

			// Resolves 'ok', 'failed' or 'stale'.
			// `filters` is the set this request asks for; it becomes appliedFilters only once the table shows it.
			const load = async ( page, filter, { withSummary = false, filters = appliedFilters } = {} ) => {
				// Only Live asks for the summary. A Live tick never supersedes a viewer's own pending request,
				// or it would show the old filters while the inputs hold the new ones.
				if ( withSummary && userLoads > 0 ) {
					return 'stale';
				}
				const token = ++loadToken;
				const values = filters;
				const pagerStatus = document.querySelector( '.aafm-pager-status' );
				if ( pagerStatus && ! withSummary ) {
					pagerStatus.textContent = this.#t( 'loadingPage', 'Loading…' );
				}
				let json;
				const tbody = wrap.querySelector( '.aafm-log-table tbody' );
				if ( ! withSummary ) {
					// A Live tick never shows placeholders: it would flicker every ten seconds.
					if ( 0 === userLoads && tbody ) {
						shownRows = [ ...tbody.children ];
					}
					userLoads += 1;
					wrap.setAttribute( 'aria-busy', 'true' );
					if ( tbody ) {
						this.#skeletonRows( tbody, 9 );
					}
				}
				try {
					json = await this.#post( 'aafm_get_log_page', {
						page,
						filter,
						...values,
						...( withSummary ? { with_summary: '1' } : {} ),
					} );
				} finally {
					if ( ! withSummary ) {
						userLoads -= 1;
						if ( 0 === userLoads ) {
							wrap.removeAttribute( 'aria-busy' );
						}
					}
				}
				if ( token !== loadToken ) {
					return 'stale';
				}
				if ( ! json?.success ) {
					if ( ! withSummary && tbody ) {
						tbody.replaceChildren( ...shownRows ); // Put back what was there before the placeholders.
					}
					setActiveFilterButton( wrap.dataset.filter ?? 'all' );
					this.#updatePager(
						Number( wrap.dataset.page ) || 1,
						Number( wrap.dataset.totalPages ) || 1
					);
					return 'failed';
				}
				const data = json.data ?? {};
				this.#renderLogRows( Array.isArray( data.rows ) ? data.rows : [], Boolean( data.filtered ) );
				wrap.dataset.page = String( data.page ?? 1 );
				wrap.dataset.filter = String( data.filter ?? filter );
				wrap.dataset.totalPages = String( data.total_pages ?? 1 );
				setActiveFilterButton( wrap.dataset.filter );
				this.#updatePager( Number( data.page ) || 1, Number( data.total_pages ) || 1 );
				if ( typeof data.total === 'number' ) {
					this.#renderLogCount( data.total, data.count_note );
				}
				appliedFilters = values;
				this.#syncExportLinkFilter( wrap.dataset.filter, values );
				// The deep-link note describes the row filter, so it goes when that filter does.
				if ( ! values.row ) {
					document.querySelector( '.aafm-log-row-note' )?.remove();
					// The address bar goes with it, or a reload brings the single-row view back.
					const pageUrl = new URL( window.location.href );
					if ( pageUrl.searchParams.has( 'row' ) ) {
						pageUrl.searchParams.delete( 'row' );
						history.replaceState( history.state, '', pageUrl );
					}
				}
				syncLive();
				if ( data.summary ) {
					this.#renderLogSummary( data.summary );
				}
				return 'ok';
			};

			segButtons.forEach( ( btn ) => {
				btn.addEventListener( 'click', () => {
					load( 1, btn.dataset.filter ?? 'all' );
				} );
			} );

			const applyBtn = document.querySelector( '#aafm-log-apply' );
			const resetBtn = document.querySelector( '#aafm-log-reset' );
			const searchBox = document.querySelector( '.aafm-log-filters [data-filter-key="q"]' );
			searchBox?.addEventListener( 'input', () => searchBox.setCustomValidity( '' ) );
			const applyFilters = () => {
				const filters = this.#logFilterValues();
				// The server ignores a one-character search, so say so with the browser's own validation bubble
				// instead of silently showing the unfiltered table.
				if ( searchBox && [ ...( filters.q ?? '' ) ].length === 1 ) {
					searchBox.setCustomValidity( this.#t( 'searchTooShort', 'Type at least 2 characters to search.' ) );
					searchBox.reportValidity();
					return;
				}
				load( 1, wrap.dataset.filter ?? 'all', { filters } );
			};
			applyBtn?.addEventListener( 'click', applyFilters );
			resetBtn?.addEventListener( 'click', () => {
				// Every input goes, including the hidden "row" field a notification link fills in,
				// so a deep-linked single row can be reset in place.
				document
					.querySelectorAll( '.aafm-log-filters [data-filter-key]' )
					.forEach( ( el ) => {
						el.value = '';
					} );
				searchBox?.setCustomValidity( '' );
				// The status segment is a filter too: Reset returns it to All.
				load( 1, 'all', { filters: {} } );
			} );
			document.querySelectorAll( '.aafm-log-filters input' ).forEach( ( input ) => {
				input.addEventListener( 'keydown', ( e ) => {
					if ( e.key === 'Enter' ) {
						e.preventDefault();
						applyFilters();
					}
				} );
			} );

			prev?.addEventListener( 'click', () => {
				const page = ( Number( wrap.dataset.page ) || 1 ) - 1;
				if ( page >= 1 ) {
					if ( page > 1 ) {
						stopLiveForPaging();
					}
					load( page, wrap.dataset.filter ?? 'all' );
				}
			} );
			next?.addEventListener( 'click', () => {
				const page = ( Number( wrap.dataset.page ) || 1 ) + 1;
				const totalPages = Number( wrap.dataset.totalPages ) || 1;
				if ( page <= totalPages ) {
					stopLiveForPaging();
					load( page, wrap.dataset.filter ?? 'all' );
				}
			} );

			// Live view: re-queries page 1 every 10 s with the current filters while the tab is
			// visible. Same handler, nonce and capability as paging; read-only. Stops on its own
			// after 15 minutes, after three failures in a row (an expired nonce answers -1, which
			// is a failure like any other) and when the viewer leaves page 1.
			const liveBtn = document.querySelector( '#aafm-log-live' );
			const liveNote = document.querySelector( '.aafm-log-live-note' );
			if ( liveBtn ) {
				let liveOn = false;
				let liveTimer = null;
				let liveStarted = 0;
				let liveFails = 0;

				const stopLive = ( why = '' ) => {
					liveOn = false;
					clearTimeout( liveTimer );
					liveTimer = null;
					liveBtn.setAttribute( 'aria-pressed', 'false' );
					liveBtn.classList.remove( 'is-active' );
					if ( liveNote ) {
						liveNote.textContent = why;
					}
				};
				// Leaving page 1 ends Live now, so the next poll cannot supersede the page request in flight.
				stopLiveForPaging = () => {
					if ( liveOn ) {
						stopLive( this.#t( 'livePage', 'Live view only follows page 1.' ) );
					}
				};
				// ponytail: every Live tick re-runs the COUNT and the page query. A text search or a user filter
				// with no date range cannot use the date index, so Live is off for those. Narrow the poll
				// (cheaper count, or a since-id probe) if Live should work with them.
				syncLive = () => {
					const blocked =
						Boolean( appliedFilters.q || appliedFilters.user ) &&
						! appliedFilters.from &&
						! appliedFilters.to;
					const hint = this.#t(
						'liveNeedsRange',
						'Live view needs a date range when a search or user filter is applied.'
					);
					if ( blocked && liveOn ) {
						stopLive( hint );
					} else if ( liveNote && ! liveOn && ( blocked || liveNote.textContent === hint ) ) {
						liveNote.textContent = blocked ? hint : '';
					}
					liveBtn.disabled = blocked;
					liveBtn.title = blocked ? hint : '';
				};
				syncLive();
				const scheduleLive = () => {
					clearTimeout( liveTimer );
					if ( liveOn && ! document.hidden ) {
						liveTimer = setTimeout( tickLive, LIVE_INTERVAL_MS );
					}
				};
				const tickLive = async () => {
					if ( ! liveOn || document.hidden ) {
						return;
					}
					if ( Date.now() - liveStarted > LIVE_MAX_MS ) {
						stopLive( this.#t( 'liveTimedOut', 'Live view paused after 15 minutes. Turn it on again to keep watching.' ) );
						return;
					}
					if ( ( Number( wrap.dataset.page ) || 1 ) > 1 ) {
						stopLive( this.#t( 'livePage', 'Live view only follows page 1.' ) );
						return;
					}
					const result = await load( 1, wrap.dataset.filter ?? 'all', { withSummary: true } );
					if ( result === 'failed' ) {
						liveFails += 1;
						if ( liveFails >= LIVE_MAX_FAILS ) {
							stopLive( this.#t( 'liveFailed', 'Live view stopped after repeated errors. Reload the page.' ) );
							return;
						}
					} else if ( result === 'ok' ) {
						liveFails = 0;
					}
					scheduleLive();
				};

				liveBtn.addEventListener( 'click', () => {
					if ( liveOn ) {
						stopLive( this.#t( 'liveStopped', 'Live view stopped.' ) );
						return;
					}
					liveOn = true;
					liveFails = 0;
					liveStarted = Date.now();
					liveBtn.setAttribute( 'aria-pressed', 'true' );
					liveBtn.classList.add( 'is-active' );
					if ( liveNote ) {
						liveNote.textContent = '';
					}
					tickLive();
				} );
				document.addEventListener( 'visibilitychange', () => {
					if ( ! liveOn ) {
						return;
					}
					if ( document.hidden ) {
						clearTimeout( liveTimer );
					} else {
						tickLive();
					}
				} );
			}
		}

		/**
		 * Build the Detail column's <td>, linking the row's identifier when the server resolved
		 * one.
		 *
		 * `row.detail_link` (when present) carries the before/id/url/after parts already split
		 * server-side, so this never concatenates untrusted text into an HTML string: the anchor
		 * is a real DOM node, its href is assigned as a property (not parsed as markup), and every
		 * text fragment goes through textContent / createTextNode. No innerHTML anywhere in this
		 * path.
		 *
		 * @param {Object} row Row object from the aafm_get_log_page response.
		 * @return {HTMLTableCellElement}
		 */
		#buildDetailCell( row ) {
			const td = document.createElement( 'td' );
			td.className = 'aafm-log-detail';
			td.classList.toggle( 'is-json', /^\s*[[{]/.test( row.detail ?? '' ) );
			// A long detail is clamped to a few lines; the title carries all of it.
			td.title = row.detail ?? '';
			const text = document.createElement( 'span' );
			text.className = 'aafm-log-detail-text';
			td.append( text );
			const link = row.detail_link;
			if ( ! link || typeof link !== 'object' ) {
				text.textContent = row.detail ?? '';
				return td;
			}
			text.append( document.createTextNode( link.before ?? '' ) );
			const anchor = document.createElement( 'a' );
			anchor.href = link.url ?? '';
			anchor.textContent = `#${ link.id ?? '' }`;
			text.append( anchor );
			text.append( document.createTextNode( link.after ?? '' ) );
			return td;
		}

		/**
		 * Replace the activity table body with a page of rows, built cell-by-cell with
		 * textContent (never innerHTML). An empty set renders a single "no activity" row.
		 *
		 * @param {Array<Object>} rows     Row objects from the aafm_get_log_page response.
		 * @param {boolean}       filtered Whether filters are applied, which changes what an empty table says.
		 */
		#renderLogRows( rows, filtered = false ) {
			const tbody = document.querySelector( '.aafm-log-table tbody' );
			if ( ! tbody ) {
				return;
			}
			tbody.replaceChildren();

			if ( ! rows.length ) {
				const tr = document.createElement( 'tr' );
				const td = document.createElement( 'td' );
				td.colSpan = 9;
				td.textContent = filtered
					? this.#t( 'noMatches', 'No entries match these filters.' )
					: this.#t( 'noActivity', 'No activity recorded yet.' );
				tr.append( td );
				tbody.append( tr );
				return;
			}

			rows.forEach( ( row ) => {
				const tr = document.createElement( 'tr' );

				// The short columns clip with an ellipsis, so each carries its full text as a title.
				const cell = ( text ) => {
					const td = document.createElement( 'td' );
					td.textContent = text ?? '';
					td.title = td.textContent;
					return td;
				};

				// The title carries the site-local time, preformatted by the server: no date maths here.
				const timeTd = cell( row.time );
				timeTd.title = row.time_title ?? timeTd.textContent;
				tr.append( timeTd );
				tr.append( cell( row.principal ) );
				tr.append( cell( row.connection ) );
				tr.append( cell( row.ability ) );
				tr.append( this.#buildDetailCell( row ) );

				const statusTd = document.createElement( 'td' );
				const pill = document.createElement( 'span' );
				const variant = String( row.variant ?? 'neutral' );
				const status = String( row.status ?? '' );
				pill.className = `aafm-pill aafm-pill-${ variant } aafm-status aafm-status-${ status }`;
				pill.textContent = status;
				statusTd.append( pill );
				tr.append( statusTd );

				tr.append( cell( row.duration ) );
				tr.append( cell( row.ip ) );
				tr.append( cell( row.arg_keys ) );
				tbody.append( tr );
			} );
		}

		/**
		 * Update the pager label and enable/disable Prev/Next for the current page.
		 *
		 * @param {number} page       Current 1-based page.
		 * @param {number} totalPages Total number of pages (at least 1).
		 */
		#updatePager( page, totalPages ) {
			const label = document.querySelector( '.aafm-pager-status' );
			if ( label ) {
				const fmt = new Intl.NumberFormat();
				label.textContent = this.#format(
					this.#t( 'pagerStatus', 'Page %1$s of %2$s' ),
					fmt.format( page ),
					fmt.format( totalPages )
				);
			}
			const prev = document.querySelector( '.aafm-pager-prev' );
			const next = document.querySelector( '.aafm-pager-next' );
			if ( prev ) {
				prev.disabled = page <= 1;
			}
			if ( next ) {
				next.disabled = page >= totalPages;
			}
		}

		/**
		 * Wire the Connection tab's OAuth and Application Passwords tabs: click or arrow keys
		 * select a tab and show its panel through the hidden attribute.
		 */
		#bindConnectionTabs() {
			const tabs = Array.from( document.querySelectorAll( '[data-conn-tab]' ) );
			if ( tabs.length < 2 ) {
				return;
			}
			const activate = ( tab ) => {
				tabs.forEach( ( t ) => {
					const on = t === tab;
					t.classList.toggle( 'is-active', on );
					t.setAttribute( 'aria-selected', on ? 'true' : 'false' );
					const panel = document.querySelector(
						`[data-conn-panel="${ t.dataset.connTab }"]`
					);
					if ( panel ) {
						panel.hidden = ! on;
					}
				} );
				this.#rovingTabindex( tabs, tab );
			};
			tabs.forEach( ( t ) => t.addEventListener( 'click', () => activate( t ) ) );
			this.#wireTablistKeys( tabs, activate );
		}

		/**
		 * Show what apps are told about identifying themselves with a web address.
		 *
		 * @param {string|undefined} text The line, from the server's answer.
		 */
		#setCimdStatus( text ) {
			const line = document.getElementById( 'aafm-lifetimes-cimd-status' );
			if ( line ) {
				line.textContent = text ?? '';
				line.hidden = ! text;
			}
		}

		/**
		 * Wire the token lifetimes card: Save enables once a lifetime or a switch differs from
		 * what was loaded, confirms before a switch is turned off, and resets the baselines from
		 * the server's answer.
		 */
		#bindLifetimesCard() {
			const save = document.getElementById( 'aafm-lifetimes-save' );
			const card = save?.closest( '#aafm-oauth-lifetimes' );
			if ( ! card ) {
				return;
			}
			const dcr = card.querySelector( '#aafm-lifetimes-dcr' );
			const cimd = card.querySelector( '#aafm-lifetimes-cimd' );
			const moved = ( input ) => input && ( input.checked ? '1' : '0' ) !== input.dataset.saved;
			const status = card.querySelector( '.aafm-lifetimes-status' );
			const seconds = ( kind ) =>
				Number( card.querySelector( `.aafm-ttl-value[data-ttl="${ kind }"]` )?.value ) *
				Number( card.querySelector( `.aafm-ttl-unit[data-ttl="${ kind }"]` )?.value );
			const changed = () =>
				[ 'access', 'refresh' ].some(
					( kind ) =>
						String( seconds( kind ) ) !==
						card.querySelector( `.aafm-ttl-value[data-ttl="${ kind }"]` )?.dataset.saved
				) || moved( dcr ) || moved( cimd );
			const refresh = () => {
				save.disabled = ! changed();
			};
			const edited = () => {
				status.textContent = ''; // A new edit makes "Saved" or an old error stale.
				refresh();
			};
			card.addEventListener( 'input', edited );
			card.addEventListener( 'change', edited );

			save.addEventListener( 'click', async () => {
				if (
					moved( dcr ) &&
					! dcr.checked &&
					! window.confirm(
						this.#t(
							'dcrOffConfirm',
							'Turn off dynamic client registration? Apps can no longer register themselves, so new connections from apps that cannot identify themselves with a web address will fail until you turn it back on.'
						)
					)
				) {
					return;
				}
				if (
					moved( cimd ) &&
					! cimd.checked &&
					! window.confirm(
						this.#t(
							'cimdOffConfirm',
							'Turn off "Let apps identify themselves with a web address"? Turning this off stops new approvals this way. Apps you already approved stay connected until you revoke them. An app that signed in this way may need to be removed and added again in the app.'
						)
					)
				) {
					return;
				}
				save.disabled = true;
				const sent = this.#snapshot( card );
				status.textContent = this.#t( 'saving', 'Saving…' );
				const json = await this.#post( 'aafm_save_oauth_lifetimes', {
					aafm_oauth_access_ttl: String( seconds( 'access' ) ),
					aafm_oauth_refresh_ttl: String( seconds( 'refresh' ) ),
					aafm_oauth_dcr_enabled: dcr?.checked ? '1' : '0',
					aafm_oauth_cimd_enabled: cimd?.checked ? '1' : '0',
				} );
				if ( ! json?.success ) {
					status.textContent =
						json?.data?.message ?? this.#t( 'requestFailed', 'Request failed.' );
					save.disabled = false;
					save.focus();
					return;
				}
				const data = json.data ?? {};
				[ 'access', 'refresh' ].forEach( ( kind ) => {
					const input = card.querySelector( `.aafm-ttl-value[data-ttl="${ kind }"]` );
					if ( input ) {
						input.dataset.saved = String( data[ kind ] ?? seconds( kind ) );
					}
				} );
				if ( dcr ) {
					this.#applyServerValue( sent, dcr, data.dcr ? '1' : '0' );
					dcr.dataset.saved = data.dcr ? '1' : '0';
				}
				if ( cimd ) {
					this.#applyServerValue( sent, cimd, data.cimd ? '1' : '0' );
					cimd.dataset.saved = data.cimd ? '1' : '0';
				}
				this.#setCimdStatus( data.cimd_status );
				status.textContent = this.#t( 'saved', 'Saved' );
				this.#markClean( card, sent );
				// Re-enabled so focus can return to it instead of dropping to the page body.
				save.disabled = false;
				save.focus();
			} );
		}

		/**
		 * Wire each grant row's Pause/Resume and Save. Save posts only the controls whose value
		 * differs from their data-aafm-saved baseline, each with that baseline, so a stale tab
		 * cannot undo another admin's change.
		 */
		#bindGrantControls() {
			const root = document.querySelector( '.aafm-oauth-manage' );
			if ( ! root ) {
				return;
			}
			const pills = {
				active: [ 'aafm-pill-success', this.#t( 'grantActive', 'Active' ) ],
				paused: [ 'aafm-pill-warn', this.#t( 'grantPaused', 'Paused' ) ],
				expired: [ 'aafm-pill-neutral', this.#t( 'grantExpired', 'Expired' ) ],
			};
			const fields = {
				preset: '.aafm-grant-preset',
				expires: '.aafm-grant-expires',
				rate: '.aafm-grant-rate',
			};
			root.addEventListener( 'click', async ( e ) => {
				const btn = e.target.closest( '.aafm-grant-pause, .aafm-grant-save' );
				const row = btn?.closest( 'tr[data-grant-row]' );
				if ( ! row || ! root.contains( btn ) ) {
					return;
				}
				const line = root.querySelector( '.aafm-grants-msg' );
				const app = row.cells[ 2 ]?.textContent.trim() ?? '';
				const say = ( text ) => {
					line.textContent = app ? `${ app }: ${ text }` : text;
					line.hidden = false;
				};
				const data = { user_id: btn.dataset.userId ?? '', client_id: btn.dataset.clientId ?? '' };
				const sent = {};
				if ( btn.classList.contains( 'aafm-grant-pause' ) ) {
					data.paused = '1' === btn.dataset.paused ? '0' : '1';
				} else {
					Object.entries( fields ).forEach( ( [ key, selector ] ) => {
						const input = row.querySelector( selector );
						if ( input && input.value !== ( input.dataset.aafmSaved ?? '' ) ) {
							data[ key ] = input.value;
							data[ `expect_${ key }` ] = input.dataset.aafmSaved ?? '';
							sent[ key ] = input;
						}
					} );
					if ( ! Object.keys( sent ).length ) {
						say( this.#t( 'grantNothingChanged', 'Nothing to save.' ) );
						return;
					}
				}
				const snap = this.#snapshot( row );
				const buttons = row.querySelectorAll( 'button' );
				buttons.forEach( ( b ) => {
					b.disabled = true;
				} );
				say( this.#t( 'saving', 'Saving…' ) );
				const json = await this.#post( 'aafm_oauth_update_grant', data );
				buttons.forEach( ( b ) => {
					b.disabled = false;
				} );
				btn.focus(); // A disabled button drops focus to the body.
				if ( ! json?.success ) {
					say( json?.data?.message ?? this.#t( 'requestFailed', 'Request failed.' ) );
					return;
				}
				const grant = json.data ?? {};
				if ( Object.keys( sent ).length ) {
					// Record what was sent, so a control edited while the save was in flight keeps its dot.
					this.#markClean( row, snap );
					// The line is a polite live region, so this is announced.
					say( this.#t( 'saved', 'Saved' ) );
				} else {
					line.hidden = true;
					line.textContent = '';
				}
				const pause = row.querySelector( '.aafm-grant-pause' );
				if ( pause ) {
					pause.dataset.paused = grant.paused ? '1' : '0';
					pause.textContent = grant.paused
						? this.#t( 'grantResume', 'Resume' )
						: this.#t( 'grantPause', 'Pause' );
					pause.setAttribute(
						'aria-label',
						this.#format(
							grant.paused
								? this.#t( 'grantResumeFor', 'Resume %s' )
								: this.#t( 'grantPauseFor', 'Pause %s' ),
							pause.dataset.who ?? ''
						)
					);
				}
				const pill = row.querySelector( '.aafm-status-cell .aafm-pill' );
				const look = pills[ grant.status ] ?? pills.active;
				if ( pill ) {
					pill.className = `aafm-pill ${ look[ 0 ] }`;
					pill.textContent = look[ 1 ];
				}
			} );
		}

		/**
		 * Remove a table row whose button just did its job, and move focus to the next row's (or
		 * the previous row's) matching button, or to the card heading when no row is left, so
		 * keyboard focus never drops to the page body.
		 *
		 * @param {?HTMLTableRowElement} row      Row to remove.
		 * @param {string}               selector The button to focus in a neighbouring row.
		 * @param {?Element}             card     Card whose heading takes focus when the table empties.
		 */
		#removeRowKeepingFocus( row, selector, card ) {
			if ( ! row ) {
				return;
			}
			const next = ( row.nextElementSibling ?? row.previousElementSibling )?.querySelector( selector );
			row.remove();
			if ( next ) {
				next.focus();
				return;
			}
			const heading = card?.querySelector( '.aafm-card-head-title' );
			if ( heading ) {
				heading.tabIndex = -1;
				heading.focus();
			}
		}

		/**
		 * Wire the Application Passwords card's Revoke buttons: confirm, revoke, then drop the row
		 * (and the user's table when it was the last row).
		 */
		#bindAppPasswordRevoke() {
			const card = document.getElementById( 'aafm-card-app-passwords' );
			if ( ! card ) {
				return;
			}
			card.addEventListener( 'click', async ( e ) => {
				const btn = e.target.closest( '.aafm-revoke-app-password' );
				if ( ! btn ) {
					return;
				}
				if (
					! window.confirm(
						this.#t(
							'appPasswordRevokeConfirm',
							'Revoke this Application Password? Anything using it stops working right away.'
						)
					)
				) {
					return;
				}
				btn.disabled = true;
				const json = await this.#post( 'aafm_revoke_app_password', {
					user_id: btn.dataset.userId ?? '',
					uuid: btn.dataset.uuid ?? '',
				} );
				if ( ! json?.success ) {
					btn.disabled = false;
					btn.focus();
					window.alert(
						json?.data?.message ??
							this.#t( 'revokeFailed', 'Could not revoke. Please try again.' )
					);
					return;
				}
				const wrap = btn.closest( '.aafm-table-wrap' );
				this.#removeRowKeepingFocus( btn.closest( 'tr' ), '.aafm-revoke-app-password', card );
				if ( wrap && ! wrap.querySelector( 'tbody tr' ) ) {
					wrap.previousElementSibling?.remove();
					wrap.remove();
				}
				const empty = card.querySelector( '.aafm-empty-state' );
				if ( empty && ! card.querySelector( '.aafm-app-passwords-table' ) ) {
					empty.hidden = false;
				}
			} );
		}

		/**
		 * Wire the pause-all button: confirm before pausing, then flip the button, the Connection
		 * tab notice and the page-header pill without a reload.
		 */
		#bindPauseAll() {
			const btn = document.getElementById( 'aafm-pause-all' );
			if ( ! btn ) {
				return;
			}
			const status = btn.parentElement?.querySelector( '.aafm-pause-all-status' );
			btn.addEventListener( 'click', async () => {
				const pausing = 'true' !== btn.getAttribute( 'aria-pressed' );
				if (
					pausing &&
					! window.confirm(
						this.#t(
							'pauseAllConfirm',
							'Pause all MCP access through this site? Every connected agent is refused until you resume.'
						)
					)
				) {
					return;
				}
				btn.disabled = true;
				const json = await this.#post( 'aafm_set_pause_all', { paused: pausing ? '1' : '0' } );
				btn.disabled = false;
				btn.focus(); // A disabled button drops focus to the body.
				if ( ! json?.success ) {
					if ( status ) {
						status.textContent =
							json?.data?.message ?? this.#t( 'requestFailed', 'Request failed.' );
					}
					return;
				}
				const paused = Boolean( json.data?.paused );
				btn.setAttribute( 'aria-pressed', paused ? 'true' : 'false' );
				btn.classList.toggle( 'aafm-btn-primary', paused );
				btn.classList.toggle( 'aafm-btn-secondary', ! paused );
				btn.textContent = paused
					? this.#t( 'resumeAll', 'Resume all access' )
					: this.#t( 'pauseAll', 'Pause all access' );
				const notice = document.querySelector( '.aafm-pause-all-notice' );
				if ( notice ) {
					notice.hidden = ! paused;
				}
				const pill = document.querySelector( '.aafm-status-pill[data-posture="paused"]' );
				if ( pill ) {
					pill.hidden = ! paused;
				}
				if ( status ) {
					status.textContent = '';
				}
			} );
		}

		/**
		 * Wire the OAuth management tables' Revoke buttons (Registered clients +
		 * Active grants). Clicks are delegated off the .aafm-oauth-manage container so
		 * a single listener covers both tables. Each revoke confirms first, then POSTs
		 * the nonce-checked AJAX action; on success the page reloads, so both cards and
		 * the grants count come from the server. On failure the button comes back with
		 * focus and the server's message.
		 */
		#bindOauthRevoke() {
			const root = document.querySelector( '.aafm-oauth-manage' );
			if ( ! root ) {
				return;
			}
			root.addEventListener( 'click', async ( e ) => {
				const clientBtn = e.target.closest( '.aafm-revoke-client' );
				const grantBtn = e.target.closest( '.aafm-revoke-grant' );
				const btn = clientBtn ?? grantBtn;
				if ( ! btn || ! root.contains( btn ) ) {
					return;
				}

				const isGrant = Boolean( grantBtn );
				const confirmMsg = isGrant
					? this.#t(
							'revokeGrantConfirm',
							'Revoke this grant? The user will have to approve again to reconnect.'
					  )
					: this.#t(
							'revokeClientConfirm',
							'Revoke this client? It is turned off and its active sessions end right away.'
					  );
				// Success reloads the page. Unsaved edits elsewhere on this tab (a grant row, the
				// lifetimes card) would go with it, so the same confirm says so first; the tab's
				// unsaved dot (#bindDirtyDots) is the record of them.
				const unsaved = false === document.querySelector( '.nav-tab[data-tab="connection"] .aafm-dirty-dot' )?.hidden;
				const prompt = unsaved
					? `${ confirmMsg } ${ this.#t( 'revokeReloadLosesEdits', 'The page reloads afterwards, and your unsaved changes on this tab will be lost.' ) }`
					: confirmMsg;
				if ( ! window.confirm( prompt ) ) {
					return;
				}

				const clientId = btn.dataset.clientId ?? '';
				btn.disabled = true;

				let json;
				if ( isGrant ) {
					json = await this.#post( 'aafm_oauth_revoke_grant', {
						user_id: btn.dataset.userId ?? '',
						client_id: clientId,
					} );
				} else {
					json = await this.#post( 'aafm_oauth_revoke_client', {
						client_id: clientId,
					} );
				}

				if ( ! json?.success ) {
					btn.disabled = false;
					btn.focus();
					window.alert(
						json?.data?.message ??
							this.#t( 'revokeFailed', 'Could not revoke. Please try again.' )
					);
					return;
				}

				// Both revokes reload. Active grants is paged on the server, so its count and rows
				// come from the server (an emptied last page clamps to the new last page there), and
				// a revoked client's people leave it, whether or not any of them are on this page.
				// Focus cannot be set from the departing document, so a one-use marker asks the next
				// load to put it on the card the revoke came from (#focusCardAfterReload).
				try {
					window.sessionStorage.setItem( 'aafmFocusCard', isGrant ? 'aafm-card-grants' : 'aafm-card-clients' );
				} catch {
					// Storage blocked: the page still reloads, focus starts at the top.
				}
				window.location.reload();
			} );
		}

		/**
		 * Client-side pager for an OAuth management table whose rows are all in the DOM
		 * (Registered clients, from aafm_oauth_list_clients()). Active grants is paged on the
		 * server instead (aafm_oauth_grants_page(), aafm_oauth_get_grant() for one row), so
		 * #bindOauthPagination() skips it. This only toggles `hidden` on a rows-per-page slice
		 * - no second query, no AJAX round trip.
		 *
		 * A MutationObserver on the <tbody> re-derives the page count whenever a row is
		 * removed, so any code that removes a row needs no knowledge of pagination. If
		 * removing a row empties the current page (the last row on the last page), the
		 * observer steps the page back and re-renders, so the pager never goes on showing a
		 * page number or a Prev/Next state the live row set no longer has.
		 *
		 * @param {HTMLTableElement} table   The table to paginate.
		 * @param {number}           perPage Rows per page.
		 */
		#paginateTable( table, perPage ) {
			const tbody = table.querySelector( 'tbody' );
			if ( ! tbody ) {
				return;
			}
			const anchor = table.closest( '.aafm-table-wrap' ) ?? table;

			const pager = document.createElement( 'div' );
			pager.className = 'aafm-pager';

			const count = document.createElement( 'span' );
			count.className = 'aafm-pager-status aafm-oauth-pager-count';

			const prev = document.createElement( 'button' );
			prev.type = 'button';
			prev.className = 'aafm-btn aafm-btn-secondary aafm-btn-sm';
			prev.textContent = this.#t( 'pagerPrevious', 'Previous' );

			const status = document.createElement( 'span' );
			status.className = 'aafm-pager-status';
			status.setAttribute( 'aria-live', 'polite' );

			const next = document.createElement( 'button' );
			next.type = 'button';
			next.className = 'aafm-btn aafm-btn-secondary aafm-btn-sm';
			next.textContent = this.#t( 'pagerNext', 'Next' );

			pager.append( count, prev, status, next );
			anchor.after( pager );

			const fmt = new Intl.NumberFormat();
			let page = 1;
			let totalPages = 1;

			const render = () => {
				const rows = Array.from( tbody.rows );
				const total = rows.length;
				totalPages = Math.max( 1, Math.ceil( total / perPage ) );
				if ( page > totalPages ) {
					page = totalPages;
				}

				// A table that already fits on one page gets no pager at all.
				pager.hidden = total <= perPage;

				rows.forEach( ( row, i ) => {
					row.hidden = Math.floor( i / perPage ) !== page - 1;
				} );

				const start = 0 === total ? 0 : ( page - 1 ) * perPage + 1;
				const end = Math.min( page * perPage, total );
				count.textContent = this.#format(
					this.#t( 'oauthPagerCount', 'Showing %1$s-%2$s of %3$s' ),
					fmt.format( start ),
					fmt.format( end ),
					fmt.format( total )
				);
				status.textContent = this.#format(
					this.#t( 'pagerStatus', 'Page %1$s of %2$s' ),
					fmt.format( page ),
					fmt.format( totalPages )
				);
				prev.disabled = page <= 1;
				next.disabled = page >= totalPages;
			};

			prev.addEventListener( 'click', () => {
				if ( page > 1 ) {
					page -= 1;
					render();
				}
			} );
			next.addEventListener( 'click', () => {
				if ( page < totalPages ) {
					page += 1;
					render();
				}
			} );

			new MutationObserver( render ).observe( tbody, { childList: true } );

			render();
		}

		/**
		 * Paginate the Connection tab's OAuth tables, ten rows per page, each with its own
		 * pager. A table marked data-aafm-server-paged (Active grants) is paged on the server
		 * with plain links, so it is skipped here and the two pagers never stack.
		 */
		#bindOauthPagination() {
			const PER_PAGE = 10;
			document.querySelectorAll( '.aafm-clients-table, .aafm-grants-table' ).forEach( ( table ) => {
				if ( ! table.hasAttribute( 'data-aafm-server-paged' ) ) {
					this.#paginateTable( table, PER_PAGE );
				}
			} );
		}

		/**
		 * After a Revoke reloads the page, put focus on the heading of the card the revoke came
		 * from (Registered clients or Active grants). The marker is one-use: it is removed before
		 * anything else, so a later reload of the same tab does not move focus again. Only the two
		 * known card ids are used as a selector.
		 */
		#focusCardAfterReload() {
			let card = null;
			try {
				card = window.sessionStorage.getItem( 'aafmFocusCard' );
				window.sessionStorage.removeItem( 'aafmFocusCard' );
			} catch {
				return;
			}
			const heading = [ 'aafm-card-grants', 'aafm-card-clients' ].includes( card ) ? document.querySelector( `#${ card } .aafm-card-head-title` ) : null;
			if ( heading ) {
				heading.setAttribute( 'tabindex', '-1' );
				heading.focus();
			}
		}

		/**
		 * The "End old tokens" button on the Active grants card: confirm, deactivate the tokens
		 * issued for an old site address, and say how many were ended. On failure the button
		 * comes back with focus and the server's message.
		 */
		#bindStaleTokens() {
			const btn = document.querySelector( '.aafm-revoke-stale-tokens' );
			const status = document.querySelector( '.aafm-stale-tokens-status' );
			if ( ! btn || ! status ) {
				return;
			}
			btn.addEventListener( 'click', async () => {
				if ( ! window.confirm( this.#t( 'staleTokensConfirm', 'End every token issued for an old address of this site? Approvals stay, but each app has to be removed and added again with the new address.' ) ) ) {
					return;
				}
				btn.disabled = true;
				status.textContent = this.#t( 'bridgeWorking', 'Working…' );
				const json = await this.#post( 'aafm_revoke_stale_tokens', {} );
				if ( ! json?.success ) {
					btn.disabled = false;
					btn.focus();
					status.textContent = json?.data?.message ?? this.#t( 'revokeFailed', 'Could not revoke. Please try again.' );
					return;
				}
				// The tokens are gone, so the warning about them goes too; the status line stays.
				btn.closest( '.aafm-stale-tokens' )?.querySelector( '.aafm-notice' )?.remove();
				btn.remove();
				status.textContent = json.data?.message ?? '';
				status.focus();
			} );
		}

		/**
		 * Wire the Registered-clients table's per-row "Agent" toggle: on change, POST the
		 * nonce-checked AJAX action that flags/unflags that client as an agent identity. On
		 * failure the checkbox reverts to its prior state so the UI never shows a state the
		 * server did not actually persist.
		 */
		#bindClientAgentToggle() {
			const root = document.querySelector( '.aafm-oauth-manage' );
			if ( ! root ) {
				return;
			}
			root.addEventListener( 'change', async ( e ) => {
				const toggle = e.target.closest( '.aafm-client-agent-toggle' );
				if ( ! toggle || ! root.contains( toggle ) ) {
					return;
				}

				const clientId = toggle.dataset.clientId ?? '';
				const desired = toggle.checked;
				toggle.disabled = true;

				const json = await this.#post( 'aafm_set_client_agent_identity', {
					client_id: clientId,
					is_agent_identity: desired ? '1' : '0',
				} );

				toggle.disabled = false;

				if ( ! json?.success ) {
					toggle.checked = ! desired;
					window.alert(
						json?.data?.message ??
							this.#t( 'agentToggleFailed', 'Could not save. Please try again.' )
					);
				}
			} );
		}

		/**
		 * The abilities catalog the allowlist picker renders from, grouped by subject exactly the
		 * way aafm_allowlist_ability_catalog() (PHP) built it - the same source
		 * aafm_allowlist_sanitize_row() validates a save against, so a picker built from this can
		 * never offer a name the server would refuse.
		 *
		 * @return {Array<{subject: string, label: string, abilities: Array<{name: string, label: string}>}>}
		 */
		#allowlistCatalog() {
			return Array.isArray( aafmAdmin?.allowlistCatalog ) ? aafmAdmin.allowlistCatalog : [];
		}

		/**
		 * Build one allowlist row's ability picker: an "All abilities" checkbox, and - visible only
		 * while that checkbox is unchecked - a plain selected-count label, a warning for the
		 * zero-selected state, a search field, and the searchable/subject-grouped checkbox list
		 * itself. Built entirely with DOM APIs (createElement/textContent/value/checked), never
		 * innerHTML, matching this file's existing convention for every dynamically-created
		 * allowlist cell.
		 *
		 * The list used to sit behind a collapsed `<details>` an operator had to notice and click.
		 * Verified working (three ticks correctly produced "3 selected"), but the operator could not
		 * find it - a grey "Choose abilities 0 selected" under a bold "All abilities" label read as
		 * disabled helper text. A chevron would only have signposted the hidden thing; the fix is to
		 * not hide it: unchecking "All abilities" IS the request to narrow, so the list it would
		 * narrow just appears there, no click, no disclosure to discover.
		 *
		 * "All" and an individual selection are mutually exclusive in the STORED shape (the server
		 * accepts only the literal string "all" or an array), so checking "All" here only hides the
		 * rest of the picker - it does not clear any ticked box - and #serializeAllowlistRow() below
		 * reports "all" whenever the toggle is checked, ignoring whatever the individual boxes show
		 * underneath. Unchecking "All" again shows exactly the selection that was there before, with
		 * nothing to re-open.
		 *
		 * @param {'all'|Array<string>} allowed Initial state: "all", or the array of allowed names.
		 * @return {HTMLElement} The `.aafm-allowlist-picker` root, ready to append to a cell.
		 */
		#buildAllowlistPicker( allowed ) {
			const isAll = 'all' === allowed;
			const names = new Set( isAll ? [] : allowed );

			const picker = document.createElement( 'div' );
			picker.className = 'aafm-allowlist-picker';
			// The order this row was stored in, kept so
			// #serializeAllowlistRow() can write it back unchanged instead of catalog order.
			picker.originalOrder = isAll ? [] : Array.from( names );
			// Read by #serializeAllowlistRow() so an unmaterialized row (see
			// buildGroups()/the IntersectionObserver below) serializes its untouched original
			// selection instead of an empty DOM query.
			picker.groupsBuilt = false;

			const allLabel = document.createElement( 'label' );
			allLabel.className = 'aafm-allowlist-all';
			const allToggle = document.createElement( 'input' );
			allToggle.type = 'checkbox';
			allToggle.className = 'aafm-allowlist-all-toggle';
			allToggle.checked = isAll;
			allLabel.append( allToggle, document.createTextNode( ' ' + this.#t( 'allowlistAll', 'All abilities (no narrowing)' ) ) );

			// Everything below is what "All abilities" narrows - hidden while there is genuinely
			// nothing to choose (All is checked), visible with no further click the moment it isn't.
			const bodyEl = document.createElement( 'div' );
			bodyEl.className = 'aafm-allowlist-picker-body';
			bodyEl.hidden = isAll;

			const count = document.createElement( 'p' );
			count.className = 'aafm-allowlist-picker-count aafm-muted';

			// aafm_ability_allowed_for_principal() (includes/allowlist.php) fails a role or client
			// closed against EVERY ability when its allowed set is a non-"all" empty array - correct,
			// fail-closed behaviour that must not change, but nothing in the UI used to say so before
			// a save. Warn plainly instead; this is advisory, never a block, since locking a scope out
			// entirely can be exactly what the operator wants.
			const warning = document.createElement( 'p' );
			warning.className = 'aafm-notice aafm-notice-warning aafm-notice-inline aafm-allowlist-warning';
			warning.textContent = this.#t(
				'allowlistZeroSelected',
				'No abilities selected. Saving now will block this scope from every ability.'
			);
			warning.hidden = true;

			const searchInput = document.createElement( 'input' );
			searchInput.type = 'search';
			searchInput.className = 'aafm-allowlist-picker-search aafm-integration-search';
			searchInput.placeholder = this.#t( 'allowlistSearch', 'Search abilities…' );
			// This field is built entirely with createElement, so it has no
			// <label> the way a server-rendered one gets - an aria-label is the only way to give it
			// a persistent accessible name.
			searchInput.setAttribute( 'aria-label', this.#t( 'allowlistSearch', 'Search abilities…' ) );
			searchInput.autocomplete = 'off';

			const groupsEl = document.createElement( 'div' );
			groupsEl.className = 'aafm-allowlist-picker-groups';

			const updateCount = () => {
				// Before the grid is built there is nothing to query in the
				// DOM - names.size (the row's untouched stored selection) is the correct count,
				// not zero.
				const checked = picker.groupsBuilt
					? groupsEl.querySelectorAll( '.aafm-allowlist-ability:checked' ).length
					: names.size;
				count.textContent = this.#format( this.#t( 'allowlistSelectedCount', '%s selected' ), checked );
				warning.hidden = 0 !== checked;
			};

			// At the supported cap (AAFM_ALLOWLIST_MAX_ROWS rows x the full catalog) building
			// every row's grid eagerly means tens of thousands of checkboxes, labels and change
			// listeners at page load. An "all" row defers the cost until "All abilities" is
			// unchecked or its search is used (below). A row that starts narrowed has a visible
			// body, so deferring only the "all" rows would still leave a set of narrowed rows as
			// the worst case. Both defer to first real need: an explicit interaction, or (for a narrowed row) the row
			// actually scrolling into view (the IntersectionObserver below). One delegated change
			// listener on the container replaces one per checkbox either way.
			let groupsBuilt = false;
			const buildGroups = () => {
				if ( groupsBuilt ) {
					return;
				}
				groupsBuilt = true;
				picker.groupsBuilt = true;
				this.#allowlistCatalog().forEach( ( group ) => {
					const fieldset = document.createElement( 'fieldset' );
					fieldset.className = 'aafm-allowlist-group';
					fieldset.dataset.subject = group.subject;
					const legend = document.createElement( 'legend' );
					legend.textContent = group.label;
					fieldset.append( legend );

					( group.abilities ?? [] ).forEach( ( ability ) => {
						const item = document.createElement( 'label' );
						item.className = 'aafm-allowlist-item';
						const box = document.createElement( 'input' );
						box.type = 'checkbox';
						box.className = 'aafm-allowlist-ability';
						box.value = ability.name;
						box.checked = names.has( ability.name );
						item.append( box, document.createTextNode( ' ' + ability.label ) );
						fieldset.append( item );
					} );

					groupsEl.append( fieldset );
				} );
			};
			groupsEl.addEventListener( 'change', ( e ) => {
				if ( e.target.classList.contains( 'aafm-allowlist-ability' ) ) {
					updateCount();
				}
			} );

			if ( ! isAll ) {
				// Build a narrowed row's grid the first time it actually scrolls into view rather
				// than unconditionally at page load - 200 narrowed rows against the full catalog
				// otherwise still build roughly 35,800 checkboxes up front, the same cost the
				// "all" case already defers. observe() on a
				// not-yet-attached element is safe: it simply reports nothing until the row is
				// appended and laid out.
				//
				// A disconnect() inside the callback alone is not enough: a row removed from the
				// DOM before it ever scrolled into view (reconciled away as a duplicate, or removed
				// by the operator) would leave this observer watching a detached element, and its
				// callback closure (over picker, buildGroups, updateCount) alive, indefinitely. Recorded on the picker itself so
				// #disconnectAllowlistObserver() can dispose of it from either removal site below.
				const observer = new IntersectionObserver( ( entries ) => {
					if ( entries.some( ( entry ) => entry.isIntersecting ) ) {
						observer.disconnect();
						buildGroups();
						updateCount();
					}
				} );
				picker.lazyObserver = observer;
				observer.observe( picker );
			}

			// Per-picker search: filters this row's own list only, the same substring-of-textContent
			// match the Abilities tab search uses, hiding an emptied group's legend along with it.
			searchInput.addEventListener( 'input', () => {
				buildGroups();
				const query = searchInput.value.trim().toLowerCase();
				groupsEl.querySelectorAll( '.aafm-allowlist-group' ).forEach( ( fieldset ) => {
					let visible = 0;
					fieldset.querySelectorAll( '.aafm-allowlist-item' ).forEach( ( item ) => {
						const isMatch = '' === query || item.textContent.toLowerCase().includes( query );
						item.hidden = ! isMatch;
						if ( isMatch ) {
							visible += 1;
						}
					} );
					fieldset.hidden = 0 === visible;
				} );
			} );

			// Hiding the body is the whole mechanism now - a hidden checkbox is neither focusable
			// nor clickable, so there is no need to also disable it, and leaving it enabled keeps its
			// checked state intact for when "All" is unchecked again.
			allToggle.addEventListener( 'change', () => {
				bodyEl.hidden = allToggle.checked;
				if ( ! allToggle.checked ) {
					buildGroups();
				}
			} );

			bodyEl.append( count, warning, searchInput, groupsEl );
			picker.append( allLabel, bodyEl );
			updateCount();

			return picker;
		}

		/**
		 * Disconnect a removed allowlist row's lazy-build
		 * IntersectionObserver, if it has one and never fired - see #buildAllowlistPicker()'s
		 * IntersectionObserver above. Call before removing $row from the DOM.
		 *
		 * @param {HTMLElement} row A `[data-allowlist-row]` element about to be removed.
		 * @return {void}
		 */
		#disconnectAllowlistObserver( row ) {
			row.querySelector( '.aafm-allowlist-picker' )?.lazyObserver?.disconnect();
		}

		/**
		 * Read one allowlist row's picker back into the shape the server expects: the literal
		 * string "all", or the array of checked ability names.
		 *
		 * Checkboxes render in catalog order, so reading DOM order back
		 * (Array.from(...checked)) would silently reorder a row's stored array on every save even
		 * when nothing about its selection changed. Keep each retained name in the order
		 * #buildAllowlistPicker() recorded as picker.originalOrder, then append any newly-checked
		 * name (not part of that order) in the deterministic catalog/DOM order it was found in.
		 *
		 * @param {HTMLElement} row A `[data-allowlist-row]` element.
		 * @return {'all'|Array<string>}
		 */
		#serializeAllowlistRow( row ) {
			const allToggle = row.querySelector( '.aafm-allowlist-all-toggle' );
			if ( allToggle?.checked ) {
				return 'all';
			}
			const picker = row.querySelector( '.aafm-allowlist-picker' );
			// A narrowed row whose grid was never materialized (it never
			// scrolled into view - see #buildAllowlistPicker()'s IntersectionObserver) has no
			// checkboxes in the DOM at all. Querying them here would read back an empty
			// selection and silently save "deny everything" for a row nobody touched; the row's
			// own untouched originalOrder is the correct, unchanged answer.
			if ( picker && ! picker.groupsBuilt ) {
				return picker.originalOrder ?? [];
			}
			const checked = new Set(
				Array.from( row.querySelectorAll( '.aafm-allowlist-ability:checked' ) ).map(
					( box ) => box.value
				)
			);
			const retained = ( picker?.originalOrder ?? [] ).filter( ( name ) => checked.has( name ) );
			const kept = new Set( retained );
			const added = Array.from( checked ).filter( ( name ) => ! kept.has( name ) );
			return [ ...retained, ...added ];
		}

		/**
		 * Hydrate one server-rendered "Allowed abilities" cell: read its `data-allowed` (the literal
		 * "all", or a JSON array of names - aafm_render_allowlist_section()'s data shell) and swap
		 * the no-JS text summary for the interactive picker built from the same state.
		 *
		 * @param {HTMLElement} cell A `.aafm-allowlist-allowed-cell`.
		 */
		#hydrateAllowlistCell( cell ) {
			let allowed = 'all';
			try {
				const parsed = JSON.parse( cell.dataset.allowed ?? '"all"' );
				allowed = 'all' === parsed || Array.isArray( parsed ) ? parsed : 'all';
			} catch {
				allowed = 'all';
			}
			cell.replaceChildren( this.#buildAllowlistPicker( allowed ) );
		}

		/**
		 * Wire the Connections tab's "Ability allowlist" card: add a scope row, remove a row,
		 * and save the whole set as one AJAX call. Every dynamically-created cell is built with
		 * DOM APIs (createElement/textContent/value), never innerHTML with interpolated input,
		 * so no separate escaping helper is needed for the values this card handles.
		 *
		 * The zero-row state renders a plain .aafm-empty-state paragraph instead of a table with
		 * an empty <tbody>, so #aafm-allowlist-table does not exist until the first row lands.
		 * Bind against the card itself (always rendered) rather than the table, delegate the
		 * remove click to the card so it still works on a table built after bind time, and build
		 * the table the first time "Add scope" needs somewhere to put a row.
		 */
		#bindAllowlist() {
			const card = document.querySelector( '.aafm-allowlist-card' );
			const saveBtn = document.getElementById( 'aafm-allowlist-save' );
			const addBtn = document.getElementById( 'aafm-allowlist-add-row' );
			if ( ! card || ! saveBtn || ! addBtn ) {
				return;
			}
			const status = document.getElementById( 'aafm-allowlist-status' );

			// The scope-id control is two <select>s (real roles, real OAuth clients - both
			// server-rendered from the same lists the rest of this tab already uses), toggled by
			// which one the scope-type select currently means. Bound once, not just inside the
			// "Add scope" handler, so a page that loads with a scope type already selected shows
			// the matching list from the start.
			const typeSelect = document.getElementById( 'aafm-allowlist-new-scope-type' );
			const roleSelect = document.getElementById( 'aafm-allowlist-new-role' );
			const clientSelect = document.getElementById( 'aafm-allowlist-new-client' );
			const syncScopeIdControl = () => {
				const isRole = 'role' === ( typeSelect?.value ?? 'role' );
				if ( roleSelect ) {
					roleSelect.hidden = ! isRole;
				}
				if ( clientSelect ) {
					clientSelect.hidden = isRole;
				}
			};
			typeSelect?.addEventListener( 'change', syncScopeIdControl );
			syncScopeIdControl();

			// Every row the server rendered starts as a data shell (a `data-allowed` JSON
			// attribute plus a plain-text summary) - swap each one for the interactive picker now.
			card.querySelectorAll( '.aafm-allowlist-allowed-cell' ).forEach( ( cell ) => {
				this.#hydrateAllowlistCell( cell );
			} );

			const allowlistBody = () => document.getElementById( 'aafm-allowlist-table' )?.querySelector( 'tbody' ) ?? null;

			// Get the <tbody> to append a new row to, building the table wrap first if this is
			// the first row added since page load.
			const ensureAllowlistBody = () => {
				const existing = allowlistBody();
				if ( existing ) {
					return existing;
				}

				document.getElementById( 'aafm-allowlist-empty' )?.remove();

				const wrap = document.createElement( 'div' );
				wrap.className = 'aafm-table-wrap';
				wrap.id = 'aafm-allowlist-table-wrap';

				const table = document.createElement( 'table' );
				table.className = 'widefat striped aafm-oauth-table aafm-allowlist-table';
				table.id = 'aafm-allowlist-table';

				const thead = document.createElement( 'thead' );
				const headRow = document.createElement( 'tr' );
				[
					this.#t( 'allowlistScope', 'Scope' ),
					this.#t( 'allowlistAllowedHeading', 'Allowed abilities' ),
					'',
				].forEach( ( text ) => {
					const th = document.createElement( 'th' );
					th.textContent = text;
					headRow.append( th );
				} );
				const action = document.createElement( 'span' );
				action.className = 'screen-reader-text';
				action.textContent = this.#t( 'allowlistActionHeading', 'Action' );
				headRow.lastElementChild.append( action );
				thead.append( headRow );

				const tbody = document.createElement( 'tbody' );
				table.append( thead, tbody );
				wrap.append( table );

				document.getElementById( 'aafm-allowlist-add' )?.before( wrap );

				return tbody;
			};

			addBtn.addEventListener( 'click', () => {
				const isRole = 'role' === ( typeSelect?.value ?? 'role' );
				const activeSelect = isRole ? roleSelect : clientSelect;
				const scopeId = activeSelect?.value ?? '';
				if ( ! scopeId ) {
					activeSelect?.focus();
					return;
				}
				// Roles show their display name once saved (aafm_render_allowlist_section() looks
				// it up by slug), so use the same text here rather than the slug. A connection row
				// shows the raw client id even after a reload - there is no separate name column to
				// read back from a stored row - so match that rather than inventing a new label.
				const scopeLabel = isRole ? ( activeSelect.selectedOptions[ 0 ]?.textContent ?? scopeId ) : scopeId;

				const row = document.createElement( 'tr' );
				row.dataset.allowlistRow = '';
				row.dataset.scopeType = isRole ? 'role' : 'oauth_client';
				row.dataset.scopeId = scopeId;

				// PHP renders the same label through aafm_render_allowlist_section()'s translated
				// strings, so a newly added row takes it from the same aafmAdmin.i18n bag; a
				// hard-coded English label would show English on a localized site until reload.
				const labelCell = document.createElement( 'td' );
				labelCell.textContent = this.#format(
					this.#t( isRole ? 'allowlistRoleLabel' : 'allowlistConnectionLabel', isRole ? 'Role: %s' : 'Connection: %s' ),
					scopeLabel
				);

				const allowedCell = document.createElement( 'td' );
				allowedCell.className = 'aafm-allowlist-allowed-cell';
				// Unrestricted until the operator narrows it - never starts as "deny everything".
				allowedCell.append( this.#buildAllowlistPicker( 'all' ) );

				const removeCell = document.createElement( 'td' );
				const removeBtn = document.createElement( 'button' );
				removeBtn.type = 'button';
				removeBtn.className = 'aafm-btn aafm-btn-secondary aafm-allowlist-remove';
				removeBtn.textContent = this.#t( 'allowlistRemove', 'Remove' );
				removeCell.append( removeBtn );

				row.append( labelCell, allowedCell, removeCell );
				ensureAllowlistBody().append( row );
				activeSelect.value = '';
			} );

			// Delegated on the card (always present) rather than the table (not present until
			// the first row exists), so a remove button works whether its row came from the
			// server or from a later "Add scope" click.
			card.addEventListener( 'click', ( e ) => {
				const btn = e.target.closest( '.aafm-allowlist-remove' );
				if ( btn ) {
					const row = btn.closest( 'tr' );
					if ( row ) {
						this.#disconnectAllowlistObserver( row );
						row.remove();
					}
				}
			} );

			saveBtn.addEventListener( 'click', async () => {
				const body = allowlistBody();
				const rows = Array.from( body?.querySelectorAll( '[data-allowlist-row]' ) ?? [] ).map( ( row ) => ( {
					scope_type: row.dataset.scopeType,
					scope_id: row.dataset.scopeId,
					allowed_abilities: this.#serializeAllowlistRow( row ),
				} ) );

				// Reconciliation below reads the DOM as it stands
				// AFTER the request resolves, so any add/remove/checkbox edit made while the
				// request was in flight was never part of `rows` above but still looked "Saved."
				// Disabling only the Save button left every other control (Add scope, Remove,
				// the ability picker's own checkboxes) live for the whole round trip. `inert`
				// makes the entire card - every control in it, not just Save - unclickable and
				// unfocusable for exactly that window, then hands interaction back once
				// reconciliation itself is done, not merely once the request resolves.
				card.inert = true;
				saveBtn.disabled = true;
				const json = await this.#post( 'aafm_save_allowlist', {
					allowlist_json: JSON.stringify( rows ),
				} );
				saveBtn.disabled = false;

				if ( json?.success ) {
					// A row naming an unknown role or OAuth client now rejects the WHOLE save
					// server-side (see aafm_ajax_save_allowlist()'s own comment), so a successful
					// response never carries a row like that - but two DOM rows can still share
					// the same scope (the operator added the same role or client twice), and the
					// server canonicalizes that down to whichever row was submitted LAST. Track
					// the last DOM row seen for each key so every earlier duplicate is removed,
					// matching what was actually stored.
					const keptKeys = new Set(
						( Array.isArray( json.data?.rows ) ? json.data.rows : [] ).map(
							( r ) => `${ r.scope_type }:${ r.scope_id }`
						)
					);
					const domRows = Array.from( body?.querySelectorAll( '[data-allowlist-row]' ) ?? [] );
					const lastRowForKey = new Map();
					domRows.forEach( ( row ) => {
						lastRowForKey.set( `${ row.dataset.scopeType }:${ row.dataset.scopeId }`, row );
					} );
					domRows.forEach( ( row ) => {
						const key = `${ row.dataset.scopeType }:${ row.dataset.scopeId }`;
						if ( ! keptKeys.has( key ) || lastRowForKey.get( key ) !== row ) {
							this.#disconnectAllowlistObserver( row );
							row.remove();
						}
					} );

					// A save replaced a malformed stored row: drop its notice, and when no scope was
					// kept show the page as the unrestricted state it now is.
					const malformedNotice = document.getElementById( 'aafm-allowlist-malformed' );
					if ( malformedNotice ) {
						malformedNotice.remove();
						if ( 0 === keptKeys.size ) {
							document.getElementById( 'aafm-allowlist-table-wrap' )?.remove();
							const empty = document.getElementById( 'aafm-allowlist-empty' );
							if ( empty ) {
								empty.hidden = false;
							}
						}
					}

					if ( status ) {
						status.textContent = this.#t( 'allowlistSaved', 'Saved.' );
					}
					this.#markClean( card );
				} else if ( status ) {
					// A row naming an unknown role or OAuth client rejects the whole save with a
					// row-specific message (aafm_ajax_save_allowlist()) - surfaced here verbatim
					// rather than a generic "Saved" the operator would have to disbelieve.
					status.textContent =
						json?.data?.message ?? this.#t( 'allowlistSaveFailed', 'Could not save. Please try again.' );
				}
				card.inert = false;
			} );
		}

		#bindResetPlugin() {
			const btn = document.querySelector( '#aafm-reset-plugin' );
			if ( ! btn ) {
				return;
			}
			const status = document.querySelector( '.aafm-reset-status' );
			btn.addEventListener( 'click', async () => {
				// Destructive + irreversible: require an explicit confirmation first.
				if ( ! window.confirm( this.#t( 'resetConfirm', 'Reset the plugin to defaults? This cannot be undone.' ) ) ) {
					return;
				}
				btn.disabled = true;
				if ( status ) {
					status.textContent = this.#t( 'resetWorking', 'Resetting…' );
				}
				const json = await this.#post( 'aafm_reset_plugin' );
				if ( json?.success ) {
					if ( status ) {
						status.textContent = this.#t( 'resetDone', 'Reset. Reloading…' );
					}
					// Reload so every tab reflects the wiped configuration.
					window.location.reload();
					return;
				}
				if ( status ) {
					status.textContent = json?.data?.message ?? this.#t( 'resetFailed', 'Reset failed.' );
				}
				btn.disabled = false;
			} );
		}

		/**
		 * The Playbooks tab: load a row into the editor, save it, delete it and add a starter, with
		 * the list updated live. Stored text reaches the editor only through .value.
		 */
		#bindPlaybooks() {
			const form = document.getElementById( 'aafm-playbook-form' );
			if ( ! form ) {
				return;
			}
			const tbody = document.querySelector( '.aafm-playbooks-table tbody' );
			const wrap = tbody?.closest( '.aafm-table-wrap' );
			const empty = document.querySelector( '.aafm-playbooks-empty' );
			const listStatus = document.querySelector( '.aafm-playbooks-list-status' );
			const starterStatus = document.querySelector( '.aafm-playbook-starters-status' );
			const status = form.querySelector( '.aafm-playbook-status' );
			const picker = form.querySelector( '.aafm-playbook-picker' );
			const ticks = Array.from( form.querySelectorAll( '.aafm-playbook-ability' ) );
			const chosenLine = form.querySelector( '.aafm-playbook-chosen' );
			const offWrap = form.querySelector( '.aafm-playbook-off-wrap' );
			const newBtn = form.querySelector( '.aafm-playbook-new' );
			const fields = {
				slug: form.querySelector( '#aafm-playbook-slug' ),
				version: form.querySelector( '#aafm-playbook-version' ),
				title: form.querySelector( '#aafm-playbook-title' ),
				description: form.querySelector( '#aafm-playbook-description' ),
				body: form.querySelector( '#aafm-playbook-body' ),
				active: form.querySelector( '#aafm-playbook-active' ),
			};
			const isDirty = () =>
				Array.from( form.querySelectorAll( 'input:not([type="hidden"]), textarea' ) )
					.filter( ( c ) => ! c.closest( '[data-aafm-untracked]' ) )
					.some( ( c ) => this.#controlValue( c ) !== ( c.dataset.aafmSaved ?? this.#controlValue( c ) ) );
			const checkedNames = () => ticks.filter( ( c ) => c.checked ).map( ( c ) => c.value );
			// Chosen line and the "off" warning follow the ticks. Text only, never markup.
			const syncPicker = () => {
				if ( ! picker ) {
					return;
				}
				const chosen = ticks.filter( ( c ) => c.checked );
				// The label's own text nodes, so a state pill is not read into the name.
				const labelOf = ( c ) =>
					Array.from( c.closest( 'label' ).childNodes )
						.filter( ( n ) => Node.TEXT_NODE === n.nodeType )
						.map( ( n ) => n.textContent )
						.join( '' )
						.trim() || c.value;
				chosenLine.textContent = chosen.length
					? this.#format( this.#t( 'playbookChosen', 'Chosen: %s.' ), chosen.map( labelOf ).join( ', ' ) )
					: this.#t( 'playbookChosenNone', 'No abilities chosen yet.' );
				const off = chosen.filter( ( c ) => c.closest( 'label' ).querySelector( '.aafm-pill' ) ).length;
				offWrap.hidden = 0 === off;
				if ( off > 0 ) {
					offWrap.querySelector( '.aafm-notice-body' ).textContent =
						1 === off
							? this.#t( 'playbookOffNoteOne', '1 of the abilities you chose is off or needs a plugin that is not active.' )
							: this.#format( this.#t( 'playbookOffNoteMany', '%d of the abilities you chose are off or need a plugin that is not active.' ), off );
				}
			};
			const confirmDiscard = () =>
				! isDirty() || window.confirm( this.#t( 'playbookDiscard', 'Discard your unsaved changes to this playbook?' ) );
			const load = ( p ) => {
				fields.slug.value = p.slug;
				fields.version.value = p.version ?? '';
				fields.title.value = p.title;
				fields.description.value = p.description;
				fields.body.value = p.body;
				fields.active.checked = p.active;
				const picked = new Set( p.abilities ?? [] );
				ticks.forEach( ( c ) => {
					c.checked = picked.has( c.value );
				} );
				resetSearch();
				syncPicker();
				status.textContent = '';
				this.#markClean( form );
			};
			const resetSearch = () => {
				const search = picker?.querySelector( '.aafm-allowlist-picker-search' );
				if ( ! search ) {
					return;
				}
				search.value = '';
				picker.querySelectorAll( '.aafm-allowlist-item, .aafm-allowlist-group' ).forEach( ( el ) => {
					el.hidden = false;
				} );
			};
			const usesText = ( uses, off ) => {
				const base = this.#format(
					this.#t( 1 === uses ? 'playbookUsesOne' : 'playbookUsesMany', 1 === uses ? 'Uses %d ability' : 'Uses %d abilities' ),
					uses
				);
				return off > 0
					? this.#format(
							this.#t( 1 === off ? 'playbookOffOne' : 'playbookOffMany', '%1$s, %2$d are off here' ),
							base,
							off
					  )
					: base;
			};
			const fromRow = ( tr ) => ( {
				slug: tr.dataset.playbookSlug,
				version: tr.dataset.playbookVersion,
				title: tr.dataset.playbookTitle,
				description: tr.dataset.playbookDescription,
				body: tr.dataset.playbookBody,
				active: '1' === tr.dataset.playbookActive,
				abilities: JSON.parse( tr.dataset.playbookAbilities || '[]' ),
			} );
			const button = ( cls, label, aria ) => {
				const b = document.createElement( 'button' );
				b.type = 'button';
				b.className = `aafm-btn aafm-btn-secondary aafm-btn-sm ${ cls }`;
				b.textContent = label;
				b.setAttribute( 'aria-label', aria );
				return b;
			};
			const cell = ( text, cls = '' ) => {
				const td = document.createElement( 'td' );
				td.textContent = text;
				if ( cls ) {
					td.className = cls;
					td.title = text;
				}
				return td;
			};
			const syncEmpty = () => {
				const none = ! tbody.querySelector( 'tr' );
				wrap.hidden = none;
				empty.hidden = ! none;
			};
			const upsertRow = ( data ) => {
				const p = data.playbook;
				const tr = document.createElement( 'tr' );
				tr.dataset.playbookSlug = p.slug;
				tr.dataset.playbookTitle = p.title;
				tr.dataset.playbookDescription = p.description;
				tr.dataset.playbookBody = p.body;
				tr.dataset.playbookActive = p.active ? '1' : '0';
				tr.dataset.playbookAbilities = JSON.stringify( p.abilities ?? [] );
				tr.dataset.playbookStarter = p.starter ?? '';
				tr.dataset.playbookVersion = data.version ?? '';
				const pill = document.createElement( 'span' );
				pill.className = `aafm-pill ${ p.active ? 'aafm-pill-success' : 'aafm-pill-neutral' }`;
				pill.textContent = p.active ? this.#t( 'playbookActive', 'Active' ) : this.#t( 'playbookOff', 'Off' );
				const pillCell = document.createElement( 'td' );
				pillCell.append( pill );
				const actions = document.createElement( 'td' );
				actions.className = 'aafm-playbook-actions';
				actions.append(
					button(
						'aafm-playbook-edit',
						this.#t( 'playbookEdit', 'Edit' ),
						this.#format( this.#t( 'playbookEditLabel', 'Edit %s' ), p.title )
					),
					' ',
					button(
						'aafm-playbook-delete',
						this.#t( 'playbookDelete', 'Delete' ),
						this.#format( this.#t( 'playbookDeleteLabel', 'Delete %s' ), p.title )
					)
				);
				tr.append(
					cell( p.title, 'aafm-playbook-title' ),
					pillCell,
					cell( usesText( data.uses_count, data.unavailable_count ), 'aafm-playbook-uses' ),
					cell( p.updated_gmt ? `${ p.updated_gmt.slice( 0, 16 ) } UTC` : '' ),
					actions
				);
				const old = tbody.querySelector( `tr[data-playbook-slug="${ CSS.escape( p.slug ) }"]` );
				if ( old ) {
					old.replaceWith( tr );
				} else {
					tbody.append( tr );
				}
				syncEmpty();
				return tr;
			};
			const setStarterState = ( starterId, added ) => {
				if ( ! starterId ) {
					return;
				}
				const btn = document.querySelector( `.aafm-playbook-starter-add[data-starter="${ CSS.escape( starterId ) }"]` );
				if ( btn ) {
					btn.disabled = added;
					btn.title = added ? this.#t( 'playbookAddedTitle', 'Already in your playbooks.' ) : '';
				}
			};

			form.addEventListener( 'submit', async ( e ) => {
				e.preventDefault();
				const submit = form.querySelector( '[type="submit"]' );
				const sent = this.#snapshot( form );
				submit.disabled = true;
				status.className = 'aafm-save-status aafm-playbook-status';
				status.textContent = this.#t( 'saving', 'Saving...' );
				const json = await this.#post( 'aafm_save_playbook', {
					slug: fields.slug.value,
					version: fields.version.value,
					title: fields.title.value,
					description: fields.description.value,
					body: fields.body.value,
					active: fields.active.checked ? '1' : '0',
					abilities: JSON.stringify( checkedNames() ),
				} );
				submit.disabled = false;
				submit.focus();
				if ( ! json?.success ) {
					status.classList.add( 'is-error' );
					status.textContent = json?.data?.message ?? this.#t( 'errorSaving', 'Error saving' );
					return;
				}
				const p = json.data.playbook;
				fields.slug.value = p.slug;
				sent.set( fields.slug, p.slug );
				fields.version.value = json.data.version ?? '';
				sent.set( fields.version, fields.version.value );
				this.#applyServerValue( sent, fields.title, p.title );
				this.#applyServerValue( sent, fields.description, p.description );
				this.#applyServerValue( sent, fields.body, p.body );
				this.#markClean( form, sent );
				upsertRow( json.data );
				setStarterState( p.starter, true );
				status.textContent = this.#t( 'saved', 'Saved' );
			} );

			newBtn.addEventListener( 'click', () => {
				if ( ! confirmDiscard() ) {
					return;
				}
				load( { slug: '', title: '', description: '', body: '', active: false, abilities: [] } );
				fields.title.focus();
			} );

			tbody?.addEventListener( 'click', async ( e ) => {
				const btn = e.target.closest( 'button' );
				const tr = btn?.closest( 'tr' );
				if ( ! tr ) {
					return;
				}
				if ( btn.classList.contains( 'aafm-playbook-edit' ) ) {
					if ( confirmDiscard() ) {
						load( fromRow( tr ) );
						fields.title.focus();
					}
					return;
				}
				if ( ! btn.classList.contains( 'aafm-playbook-delete' ) ) {
					return;
				}
				if ( ! window.confirm( this.#t( 'playbookDeleteConfirm', 'Delete this playbook? Agents will no longer be able to load it.' ) ) ) {
					return;
				}
				const slug = tr.dataset.playbookSlug;
				btn.disabled = true;
				listStatus.className = 'aafm-save-status aafm-playbooks-list-status';
				listStatus.textContent = this.#t( 'saving', 'Saving...' );
				const json = await this.#post( 'aafm_delete_playbook', { slug } );
				if ( ! json?.success ) {
					btn.disabled = false;
					btn.focus();
					listStatus.classList.add( 'is-error' );
					listStatus.textContent = json?.data?.message ?? this.#t( 'errorSaving', 'Error saving' );
					return;
				}
				const next = tr.nextElementSibling ?? tr.previousElementSibling;
				tr.remove();
				syncEmpty();
				// Another remaining row may still carry the starter, so the button follows the rows left.
				const starterId = tr.dataset.playbookStarter;
				if ( starterId ) {
					setStarterState( starterId, !! tbody.querySelector( `tr[data-playbook-starter="${ CSS.escape( starterId ) }"]` ) );
				}
				if ( fields.slug.value === slug ) {
					fields.slug.value = '';
					this.#markClean( form );
				}
				listStatus.textContent = this.#t( 'playbookDeleted', 'Deleted' );
				( next?.querySelector( '.aafm-playbook-edit' ) ?? newBtn ).focus();
			} );

			picker?.addEventListener( 'change', ( e ) => {
				if ( e.target.classList.contains( 'aafm-playbook-ability' ) ) {
					syncPicker();
				}
			} );
			// Same match as the Connection tab picker: case-insensitive substring of the item's text,
			// an emptied group hides with its legend. Never touches a tick.
			const search = picker?.querySelector( '.aafm-allowlist-picker-search' );
			search?.addEventListener( 'input', () => {
				const query = search.value.trim().toLowerCase();
				picker.querySelectorAll( '.aafm-allowlist-group' ).forEach( ( group ) => {
					let visible = 0;
					group.querySelectorAll( '.aafm-allowlist-item' ).forEach( ( item ) => {
						const match = '' === query || item.textContent.toLowerCase().includes( query );
						item.hidden = ! match;
						visible += match ? 1 : 0;
					} );
					group.hidden = 0 === visible;
				} );
			} );
			search?.addEventListener( 'keydown', ( e ) => {
				if ( 'Enter' === e.key ) {
					e.preventDefault();
				}
			} );

			document.querySelectorAll( '.aafm-playbook-starter-add' ).forEach( ( btn ) => {
				btn.addEventListener( 'click', async () => {
					btn.disabled = true;
					starterStatus.className = 'aafm-save-status aafm-playbook-starters-status';
					starterStatus.textContent = this.#t( 'saving', 'Saving...' );
					const json = await this.#post( 'aafm_add_starter_playbook', { starter: btn.dataset.starter } );
					if ( ! json?.success ) {
						btn.disabled = false;
						btn.focus();
						starterStatus.classList.add( 'is-error' );
						starterStatus.textContent = json?.data?.message ?? this.#t( 'errorSaving', 'Error saving' );
						return;
					}
					starterStatus.textContent = '';
					const tr = upsertRow( json.data );
					setStarterState( json.data.playbook.starter, true );
					listStatus.className = 'aafm-save-status aafm-playbooks-list-status';
					listStatus.textContent = this.#t( 'playbookAdded', 'Added. It is switched Off until you turn it on.' );
					tr.querySelector( '.aafm-playbook-edit' )?.focus();
				} );
			} );
		}

		/**
		 * Drive the first-run Quick Connect wizard: step progression, the OAuth toggle and its
		 * live/inert endpoint field, the app-password path, the write toggle, and finish/dismiss.
		 *
		 * The wizard markup is rendered server-side only when setup is due, so this returns early
		 * when the modal is absent. OAuth is written to the option (aafm_quickconnect_oauth) only on
		 * an explicit operator action: copying the endpoint URL, flipping the switch, or the
		 * "Continue" click past the connection step. Never on load.
		 */
		#bindQuickConnect() {
			const root = document.querySelector( '#aafm-qc' );
			if ( ! root ) {
				return;
			}

			const reduce = window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
			const state = { step: 1, oauth: true, write: false, method: 'oauth' };

			const modal = root.querySelector( '.aafm-qc-modal' );
			const qcTitle = root.querySelector( '#aafm-qc-title' );
			const { isOpen, landFocus } = this.#quickConnectFocus( root, modal );

			const jobs = {
				1: root.querySelector( '[data-qc-job="1"]' ),
				2: root.querySelector( '[data-qc-job="2"]' ),
				3: root.querySelector( '[data-qc-job="3"]' ),
			};
			const segs = Array.from( root.querySelectorAll( '[data-qc-seg]' ) );
			const stepNow = root.querySelector( '[data-qc-stepnow]' );
			const meter = root.querySelector( '.aafm-qc-meter' );

			const setTag = ( job, kind, text ) => {
				const tag = job.querySelector( '[data-qc-tag]' );
				if ( tag ) {
					tag.className = 'aafm-qc-tag ' + kind;
					tag.textContent = text;
				}
			};

			const render = () => {
				[ 1, 2, 3 ].forEach( ( i ) => {
					const job = jobs[ i ];
					// A collapsed step is zero-height but still laid out, so without inert
					// its controls stay tabbable and in the accessibility tree: a keyboard
					// user tabbing through step 1 could reach - and fire - "Finish setup".
					// inert takes the whole subtree out of both. Browsers without it behave
					// as the wizard did before, so this can only improve matters.
					// Driven as an attribute, not the property, so the markup and the focus
					// trap's [inert] filter agree even on an engine that does not implement it.
					job.querySelector( '.aafm-qc-job-body' )?.toggleAttribute( 'inert', i !== state.step );
					const head = job.querySelector( '.aafm-qc-job-head' );
					head?.setAttribute( 'aria-expanded', String( i === state.step ) );
					// Only a done step's head reopens it (the click handler below); the rest cannot act.
					head?.setAttribute( 'aria-disabled', String( i >= state.step ) );
					job.classList.remove( 'is-current', 'is-done', 'is-todo' );
					if ( i < state.step ) {
						job.classList.add( 'is-done' );
						setTag( job, 'done', this.#t( 'saved', 'Saved' ) );
					} else if ( i === state.step ) {
						job.classList.add( 'is-current' );
						setTag( job, 'now', this.#t( 'qcInProgress', 'In progress' ) );
					} else {
						job.classList.add( 'is-todo' );
						setTag( job, 'todo', this.#t( 'qcNotStarted', 'Not started' ) );
					}
				} );
				segs.forEach( ( seg, idx ) => {
					seg.classList.remove( 'is-fill', 'is-current' );
					const n = idx + 1;
					if ( n < state.step ) {
						seg.classList.add( 'is-fill' );
					} else if ( n === state.step ) {
						seg.classList.add( 'is-current' );
					}
				} );
				if ( stepNow ) {
					stepNow.textContent = String( state.step );
					// The meter is a progressbar; its announced value follows the visible step.
					meter?.setAttribute( 'aria-valuenow', String( state.step ) );
					meter?.setAttribute( 'aria-valuetext', this.#format( this.#t( 'qcStepOf', 'Step %1$s of 3' ), String( state.step ) ) );
				}
				const active = jobs[ state.step ];
				if ( active ) {
					active.scrollIntoView( { behavior: reduce ? 'auto' : 'smooth', block: 'nearest' } );
				}
			};

			// Advancing collapses the step the user was standing in, and the control they just
			// pressed goes inert with it, which would drop focus on <body> and strand the
			// keyboard outside the dialog. Move focus to the new step's header button instead: it
			// names where they have landed, and on the current step it does nothing when pressed.
			const focusStep = () => {
				jobs[ state.step ]?.querySelector( '.aafm-qc-job-head' )?.focus();
			};

			const goStep = ( n ) => {
				state.step = Math.max( 1, Math.min( 3, n ) );
				render();
				focusStep();
			};

			// Re-open a completed step by clicking its header.
			[ 1, 2, 3 ].forEach( ( i ) => {
				jobs[ i ].querySelector( '.aafm-qc-job-head' ).addEventListener( 'click', () => {
					if ( jobs[ i ].classList.contains( 'is-done' ) ) {
						goStep( i );
					}
				} );
			} );

			// ---- Job 1: OAuth toggle + endpoint field ----
			const oauth = root.querySelector( '[data-qc-oauth]' );
			const urlField = root.querySelector( '[data-qc-urlfield]' );
			const urlCopy = urlField.querySelector( '.aafm-qc-ucopy' );
			const nextline = root.querySelector( '[data-qc-nextline]' );
			const hint = root.querySelector( '[data-qc-hint]' );

			// What the database holds. The switch renders on (the recommended choice) even on a new
			// install where OAuth is still off, so this is what decides whether a write is needed.
			let oauthSaved = oauth.dataset.qcOauthSaved === '1';
			const oauthOnHint = () => ( oauthSaved
				? this.#t( 'qcOauthSaved', 'OAuth is on. Paste the URL into your agent, then continue.' )
				: this.#t( 'qcOauthOn', 'Copy the URL to turn OAuth on, then continue.' ) );

			// Write the switch's state when it differs from the saved one. Returns false only when a
			// needed write failed, with the reason shown in the hint.
			const saveOauth = async () => {
				const wanted = oauth.checked;
				if ( wanted === oauthSaved ) {
					return true;
				}
				const json = await this.#post( 'aafm_quickconnect_oauth', { enabled: wanted ? 1 : 0 } );
				if ( ! json?.success ) {
					if ( hint ) {
						hint.textContent = json?.data?.message ?? this.#t( 'requestFailed', 'Request failed.' );
					}
					return false;
				}
				oauthSaved = wanted;
				if ( hint && oauth.checked ) {
					hint.textContent = oauthOnHint();
				}
				return true;
			};

			const applyOauth = () => {
				state.oauth = oauth.checked;
				if ( oauth.checked ) {
					urlField.classList.add( 'is-live' );
					urlField.classList.remove( 'is-inert' );
					urlCopy.disabled = false;
					nextline.classList.remove( 'is-hidden' );
					state.method = 'oauth';
					if ( hint ) {
						hint.textContent = oauthOnHint();
					}
				} else {
					urlField.classList.remove( 'is-live' );
					urlField.classList.add( 'is-inert' );
					urlCopy.disabled = true;
					nextline.classList.add( 'is-hidden' );
					state.method = 'apppw';
					if ( hint ) {
						hint.textContent = this.#t( 'qcOauthOff', 'OAuth is off. Use the application-password path below, or turn OAuth on.' );
					}
				}
			};
			// The switch saves itself once something is saved: turning it off after a copy must not
			// leave OAuth on behind a switch that reads off. Before any save, off is already the
			// stored state, so no write happens.
			oauth.addEventListener( 'change', () => {
				applyOauth();
				saveOauth();
			} );
			// Copying the URL, by the button or a keyboard copy from the field, turns OAuth on in the
			// background, so a URL pasted into ChatGPT or Claude before Continue already works.
			urlCopy.addEventListener( 'click', () => saveOauth() );
			urlField.addEventListener( 'copy', () => saveOauth() );

			// ---- Job 1: app-password disclosure ----
			const alt = root.querySelector( '[data-qc-altauth]' );
			const altTrigger = root.querySelector( '[data-qc-alttrigger]' );
			const altPanel = alt.querySelector( '.aafm-qc-altpanel' );
			altTrigger.addEventListener( 'click', () => {
				const open = alt.classList.toggle( 'is-open' );
				altTrigger.setAttribute( 'aria-expanded', String( open ) );
				// Same collapse trick as the steps, same fix: the closed panel's Create-user
				// button, profile link, and copy control must not be tabbable while the
				// trigger reports aria-expanded="false".
				altPanel?.toggleAttribute( 'inert', ! open );
			} );

			// Create the dedicated agent user (reuses the real aafm_create_agent_user action,
			// which stamps the plugin marker). Mirrors #bindCreateUser's DOM-only status output.
			const createUser = root.querySelector( '#aafm-qc-create-user' );
			const userStatus = root.querySelector( '[data-qc-userstatus]' );
			const substepA = root.querySelector( '[data-qc-substep="a"]' );
			createUser.addEventListener( 'click', async () => {
				userStatus.textContent = this.#t( 'creating', 'Creating…' );
				userStatus.classList.remove( 'is-ok' );
				const json = await this.#post( 'aafm_create_agent_user', { login: 'mcp-agent' } );
				userStatus.textContent = '';
				if ( json?.success ) {
					userStatus.classList.add( 'is-ok' );
					userStatus.textContent = this.#t( 'qcUserCreated', 'mcp-agent created (subscriber)' );
					substepA.classList.add( 'is-ok' );
					createUser.disabled = true;
					state.method = state.oauth ? 'oauth' : 'apppw';
				} else {
					userStatus.textContent = json?.data?.message ?? this.#t( 'errorUnknown', 'unknown' );
					const editUrl = json?.data?.edit_url;
					if ( editUrl ) {
						const link = document.createElement( 'a' );
						link.href = editUrl;
						link.textContent = this.#t( 'editUser', 'Edit user' );
						userStatus.append( ' ', link );
						substepA.classList.add( 'is-ok' );
					}
				}
			} );

			// ---- Job 1: Continue saves whatever the switch says, if a copy has not already ----
			// Only advance when the write actually succeeded, so a denied, expired-nonce, or failed
			// call surfaces an error here instead of letting Finish later report a connection that is
			// not really on. Mirrors the finish handler's inline-error pattern.
			root.querySelector( '[data-qc-next="2"]' ).addEventListener( 'click', async () => {
				if ( await saveOauth() ) {
					goStep( 2 );
				}
			} );

			// ---- Job 2: write toggle ----
			const write = root.querySelector( '[data-qc-write]' );
			const writeWarn = root.querySelector( '[data-qc-writewarn]' );
			write.addEventListener( 'change', () => {
				state.write = write.checked;
				writeWarn.classList.toggle( 'is-open', write.checked );
			} );
			root.querySelector( '[data-qc-next="3"]' ).addEventListener( 'click', () => goStep( 3 ) );

			// ---- Back buttons ----
			root.querySelectorAll( '[data-qc-back]' ).forEach( ( btn ) => {
				btn.addEventListener( 'click', () => goStep( Number( btn.dataset.qcBack ) ) );
			} );

			// ---- Job 3: finish ----
			const finishBtn = root.querySelector( '#aafm-qc-finish' );
			finishBtn.addEventListener( 'click', async () => {
				finishBtn.disabled = true;
				const json = await this.#post( 'aafm_quickconnect_finish', {
					write: state.write ? 1 : 0,
					preset: root.querySelector( '[data-qc-preset]' )?.value ?? '',
				} );
				if ( ! json?.success ) {
					finishBtn.disabled = false;
					if ( hint ) {
						hint.textContent = json?.data?.message ?? this.#t( 'requestFailed', 'Request failed.' );
					}
					return;
				}
				this.#quickConnectSucceed( root, state, reduce );
			} );

			// ---- Permanent opt-out ----
			root.querySelector( '#aafm-qc-dismiss' ).addEventListener( 'click', async () => {
				const json = await this.#post( 'aafm_quickconnect_dismiss' );
				if ( ! json?.success ) {
					if ( hint ) {
						hint.textContent = json?.data?.message ?? this.#t( 'requestFailed', 'Request failed.' );
					}
					return;
				}
				root.classList.add( 'is-closed' );
				landFocus();
			} );

			// ---- Go to dashboard from the success screen ----
			const goDash = root.querySelector( '#aafm-qc-godash' );
			if ( goDash ) {
				goDash.addEventListener( 'click', () => {
					window.location.href = 'admin.php?page=agent-abilities-for-mcp';
				} );
			}

			// ---- Temporary close: X, scrim, Esc. Sets no flag, so it reopens next visit. ----
			const closeTemp = () => {
				root.classList.add( 'is-closed' );
				landFocus();
			};
			root.querySelectorAll( '[data-qc-close]' ).forEach( ( el ) => {
				el.addEventListener( 'click', closeTemp );
			} );
			document.addEventListener( 'keydown', ( e ) => {
				if ( 'Escape' === e.key && isOpen() ) {
					closeTemp();
				}
			} );

			render();
			applyOauth();

			// Opening focus goes to the dialog's own title, so a screen reader starts by
			// announcing what this thing is rather than reading from wherever the page
			// happened to leave focus.
			qcTitle?.focus();
		}

		/**
		 * Keep keyboard focus inside the Quick Connect dialog while it is open, and hand it
		 * somewhere sensible when it closes.
		 *
		 * The overlay is aria-modal="true", which tells assistive tech the rest of the page
		 * does not exist, so focus has to honour that claim. The trap is scoped to the modal
		 * rather than applying `inert` to the page behind it because the overlay is rendered
		 * inside .aafm-wrap: inerting an ancestor would inert the dialog with it.
		 *
		 * @param {HTMLElement} root  The wizard root (.aafm-qc-overlay).
		 * @param {HTMLElement} modal The dialog itself (.aafm-qc-modal).
		 * @return {{isOpen: () => boolean, landFocus: () => void}} Open test + close-time focus handoff.
		 */
		#quickConnectFocus( root, modal ) {
			const FOCUSABLE = [
				'a[href]',
				'button:not([disabled])',
				'input:not([disabled])',
				'select:not([disabled])',
				'textarea:not([disabled])',
				'[tabindex]:not([tabindex="-1"])',
			].join( ',' );

			const isOpen = () => ! root.classList.contains( 'is-closed' );

			// What can actually be tabbed to right now: rendered, and not sitting inside a
			// collapsed step or a closed disclosure (both of which are marked inert).
			const tabbables = () =>
				Array.from( modal.querySelectorAll( FOCUSABLE ) ).filter(
					( el ) => ! el.closest( '[inert]' ) && el.getClientRects().length > 0
				);

			modal.addEventListener( 'keydown', ( e ) => {
				if ( 'Tab' !== e.key ) {
					return;
				}
				const list = tabbables();
				if ( ! list.length ) {
					return;
				}
				const first = list[ 0 ];
				const last = list[ list.length - 1 ];
				const inside = modal.contains( document.activeElement );
				if ( e.shiftKey && ( ! inside || document.activeElement === first ) ) {
					e.preventDefault();
					last.focus();
				} else if ( ! e.shiftKey && ( ! inside || document.activeElement === last ) ) {
					e.preventDefault();
					first.focus();
				}
			} );

			// Tab is not the only way out: find-in-page, a browser extension, or a control
			// disappearing under focus can all land it on the page behind. Pull it back.
			document.addEventListener( 'focusin', ( e ) => {
				if ( ! isOpen() || modal.contains( e.target ) ) {
					return;
				}
				const list = tabbables();
				if ( list.length ) {
					list[ 0 ].focus();
				}
			} );

			// On close, focus the plugin page's own heading rather than dropping it on <body>,
			// which would restart tabbing from the top of the admin chrome.
			const landFocus = () => {
				// The h1 sits inside .aafm-page-head > .title-wrap, so a child combinator off
				// .aafm-wrap misses it. Descendant match, with the wrap itself as the fallback.
				const heading = document.querySelector( '.aafm-wrap .aafm-page-head h1' )
					|| document.querySelector( '.aafm-wrap h1' );
				if ( ! heading ) {
					return;
				}
				heading.setAttribute( 'tabindex', '-1' );
				heading.focus();
			};

			return { isOpen, landFocus };
		}

		/**
		 * Show the wizard's success receipt and (unless reduced motion) fire the confetti.
		 *
		 * @param {HTMLElement} root   The wizard root.
		 * @param {Object}      state  The wizard state (method + write).
		 * @param {boolean}     reduce Whether reduced motion is preferred.
		 */
		#quickConnectSucceed( root, state, reduce ) {
			const method = 'apppw' === state.method
				? this.#t( 'qcMethodAppPassword', 'Application password' )
				: this.#t( 'qcMethodOauth', 'OAuth' );
			root.querySelector( '[data-qc-rmethod]' ).textContent = method;
			const writeVal = root.querySelector( '[data-qc-rwrite]' );
			const writeIcon = root.querySelector( '[data-qc-rwriteicon]' );
			if ( state.write ) {
				writeVal.textContent = this.#t( 'qcOn', 'On' );
				writeIcon.classList.add( 'is-amber' );
			} else {
				writeVal.textContent = this.#t( 'qcOff', 'Off' );
				writeIcon.classList.remove( 'is-amber' );
			}
			root.querySelector( '[data-qc-body]' ).style.display = 'none';
			root.querySelector( '.aafm-qc-foot' ).style.display = 'none';
			const meter = root.querySelector( '.aafm-qc-meter' );
			if ( meter ) {
				meter.style.display = 'none';
			}
			root.querySelector( '[data-qc-success]' ).classList.add( 'is-shown' );
			// The button that was focused just went display:none with the step list, so put
			// focus on the receipt's only control instead of letting it fall to <body>.
			root.querySelector( '#aafm-qc-godash' )?.focus();
			if ( ! reduce ) {
				this.#quickConnectConfetti( root );
			}
		}

		/**
		 * A self-contained canvas confetti burst for the success moment. No external library or
		 * asset; a static inline SVG stands in under prefers-reduced-motion (handled in CSS).
		 *
		 * @param {HTMLElement} root The wizard root.
		 */
		#quickConnectConfetti( root ) {
			const cv = root.querySelector( '[data-qc-confetti]' );
			const modal = root.querySelector( '.aafm-qc-modal' );
			const success = root.querySelector( '[data-qc-success]' );
			if ( ! cv || ! modal ) {
				return;
			}
			const dpr = Math.min( window.devicePixelRatio || 1, 2 );
			const w = modal.clientWidth;
			const h = success.clientHeight || 340;
			cv.width = w * dpr;
			cv.height = h * dpr;
			cv.style.width = w + 'px';
			cv.style.height = h + 'px';
			const ctx = cv.getContext( '2d' );
			ctx.scale( dpr, dpr );

			const colors = [ '#2271b1', '#135e96', '#dba617', '#00a32a', '#8ec5e8' ];
			const parts = Array.from( { length: 130 }, () => {
				const fromLeft = Math.random() < 0.5;
				return {
					x: fromLeft ? w * 0.16 : w * 0.84,
					y: h * 0.3,
					vx: ( fromLeft ? 1 : -1 ) * ( 2 + Math.random() * 5 ),
					vy: -( 6 + Math.random() * 7 ),
					g: 0.24 + Math.random() * 0.12,
					s: 5 + Math.random() * 6,
					rot: Math.random() * Math.PI,
					vr: ( Math.random() - 0.5 ) * 0.32,
					c: colors[ ( Math.random() * colors.length ) | 0 ],
					shape: Math.random() < 0.35 ? 'c' : 'r',
					life: 1,
				};
			} );

			let raf;
			let t0 = performance.now();
			const tick = ( now ) => {
				const dt = Math.min( 2, ( now - t0 ) / 16.67 );
				t0 = now;
				ctx.clearRect( 0, 0, w, h );
				let alive = 0;
				parts.forEach( ( p ) => {
					p.vy += p.g * dt;
					p.x += p.vx * dt;
					p.y += p.vy * dt;
					p.rot += p.vr * dt;
					if ( p.y > h * 0.42 ) {
						p.life -= 0.012 * dt;
					}
					if ( p.life <= 0 ) {
						return;
					}
					alive++;
					ctx.save();
					ctx.globalAlpha = Math.max( 0, p.life );
					ctx.translate( p.x, p.y );
					ctx.rotate( p.rot );
					ctx.fillStyle = p.c;
					if ( 'c' === p.shape ) {
						ctx.beginPath();
						ctx.arc( 0, 0, p.s * 0.5, 0, 7 );
						ctx.fill();
					} else {
						ctx.fillRect( -p.s / 2, -p.s / 2, p.s, p.s * 0.62 );
					}
					ctx.restore();
				} );
				if ( alive > 0 ) {
					raf = requestAnimationFrame( tick );
				} else {
					ctx.clearRect( 0, 0, w, h );
				}
			};
			raf = requestAnimationFrame( tick );
			window.setTimeout( () => window.cancelAnimationFrame( raf ), 5000 );
		}
	}

	document.addEventListener( 'DOMContentLoaded', () => new AafmAdmin() );
} )();
