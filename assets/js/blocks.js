/**
 * Kreosus blocks: Support button, Badge, Creator card and Supporters only.
 * Plain JavaScript on the wp.* globals, no build step. The front end is
 * rendered in PHP (Kreosus_Embeds, Kreosus_Gate).
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var be = wp.blockEditor;
	var c = wp.components;
	var SSR = wp.serverSideRender;
	var data = window.kreosusEditor || { creator: '', tiers: [] };

	var icon = el(
		'svg',
		{ viewBox: '0 0 64.54 60.07', xmlns: 'http://www.w3.org/2000/svg' },
		el( 'path', {
			d: 'M30.03 60.07A30 30 0 1 1 48.92 6.68l-1.89 2.33a27 27 0 1 0-17 48.06 26.78 26.78 0 0 0 16.85-5.89l1.87 2.34a29.74 29.74 0 0 1-18.72 6.55z',
		} )
	);

	function creatorControl( props ) {
		return el( c.TextControl, {
			label: __( 'Creator', 'kreosus' ),
			help: data.creator
				? sprintf(
						/* translators: %s: the connected creator's Kreosus URL name. */
						__( 'Leave empty for %s.', 'kreosus' ),
						data.creator
				  )
				: __( 'The creator’s Kreosus URL name.', 'kreosus' ),
			value: props.attributes.creator,
			onChange: function ( value ) {
				props.setAttributes( { creator: value.trim() } );
			},
		} );
	}

	function languageControl( props ) {
		return el( c.SelectControl, {
			key: 'lang',
			label: __( 'Language', 'kreosus' ),
			value: props.attributes.lang,
			options: [
				{ value: '', label: __( 'The page’s language', 'kreosus' ) },
				{ value: 'tr', label: 'Türkçe' },
				{ value: 'en', label: 'English' },
			],
			onChange: function ( value ) {
				props.setAttributes( { lang: value } );
			},
		} );
	}

	function preview( name, props, controls ) {
		return el(
			'div',
			be.useBlockProps(),
			el( be.InspectorControls, null, el( c.PanelBody, { title: __( 'Settings', 'kreosus' ) }, controls ) ),
			props.attributes.creator || data.creator
				? el( SSR, { block: name, attributes: props.attributes } )
				: el( c.Placeholder, {
						icon: icon,
						label: __( 'Kreosus', 'kreosus' ),
						instructions: __( 'Connect the site in Settings > Kreosus, or enter a creator.', 'kreosus' ),
				  }, creatorControl( props ) )
		);
	}

	wp.blocks.registerBlockType( 'kreosus/support-button', {
		apiVersion: 3,
		title: __( 'Kreosus support button', 'kreosus' ),
		description: __( 'A button to the creator’s Kreosus page.', 'kreosus' ),
		category: 'embed',
		icon: icon,
		attributes: { creator: { type: 'string', default: '' }, lang: { type: 'string', default: '' } },
		edit: function ( props ) {
			return preview( 'kreosus/support-button', props, [
				creatorControl( props ),
				languageControl( props ),
			] );
		},
		save: function () {
			return null;
		},
	} );

	wp.blocks.registerBlockType( 'kreosus/badge', {
		apiVersion: 3,
		title: __( 'Kreosus badge', 'kreosus' ),
		description: __( 'A small Kreosus badge that links to the creator’s page.', 'kreosus' ),
		category: 'embed',
		icon: icon,
		attributes: { creator: { type: 'string', default: '' }, type: { type: 'string', default: 'support' }, lang: { type: 'string', default: '' } },
		edit: function ( props ) {
			return preview( 'kreosus/badge', props, [
				creatorControl( props ),
				el( c.SelectControl, {
					key: 'type',
					label: __( 'Badge shows', 'kreosus' ),
					value: props.attributes.type,
					options: [
						{ value: 'support', label: __( 'Support', 'kreosus' ) },
						{ value: 'supporters', label: __( 'Supporter count', 'kreosus' ) },
						{ value: 'goal', label: __( 'Goal', 'kreosus' ) },
					],
					onChange: function ( value ) {
						props.setAttributes( { type: value } );
					},
				} ),
				languageControl( props ),
			] );
		},
		save: function () {
			return null;
		},
	} );

	wp.blocks.registerBlockType( 'kreosus/creator-card', {
		apiVersion: 3,
		title: __( 'Kreosus creator card', 'kreosus' ),
		description: __( 'The creator’s Kreosus card, or a public post of theirs.', 'kreosus' ),
		category: 'embed',
		icon: icon,
		attributes: { creator: { type: 'string', default: '' }, post: { type: 'string', default: '' }, lang: { type: 'string', default: '' } },
		edit: function ( props ) {
			return preview( 'kreosus/creator-card', props, [
				creatorControl( props ),
				el( c.TextControl, {
					key: 'post',
					label: __( 'Post id (optional)', 'kreosus' ),
					value: props.attributes.post,
					onChange: function ( value ) {
						props.setAttributes( { post: value.replace( /[^0-9]/g, '' ) } );
					},
				} ),
				languageControl( props ),
			] );
		},
		save: function () {
			return null;
		},
	} );

	var MAX_STAGES = 4;

	var visibilityOptions = [
		{ value: 'active_supporters', label: __( 'Active supporters', 'kreosus' ) },
		{ value: 'all_supporters', label: __( 'All supporters, past ones included', 'kreosus' ) },
		{ value: 'custom', label: __( 'A schedule', 'kreosus' ) },
	];

	var stageOptions = [
		{ value: 'tier', label: __( 'A tier or higher', 'kreosus' ) },
		{ value: 'active_supporters', label: __( 'Active supporters', 'kreosus' ) },
		{ value: 'all_supporters', label: __( 'All supporters', 'kreosus' ) },
		{ value: 'public', label: __( 'Everyone', 'kreosus' ) },
	];

	var tierOptions = [ { value: '', label: __( 'Tier', 'kreosus' ) } ].concat(
		data.tiers.map( function ( tier ) {
			return { value: String( tier.id ), label: tier.label };
		} )
	);

	// The audience of a block: visibility and schedule, else the 0.1 tier attribute.
	function audienceOf( attributes ) {
		if ( attributes.visibility ) {
			return { visibility: attributes.visibility, schedule: attributes.schedule || [] };
		}
		if ( attributes.tier && 'any' !== attributes.tier ) {
			return { visibility: 'custom', schedule: [ { audience: 'tier', tier_id: parseInt( attributes.tier, 10 ) } ] };
		}
		return { visibility: 'active_supporters', schedule: [] };
	}

	function tierName( id ) {
		for ( var i = 0; i < data.tiers.length; i++ ) {
			if ( String( data.tiers[ i ].id ) === String( id ) ) {
				return data.tiers[ i ].label;
			}
		}
		/* translators: %s: a tier id. */
		return sprintf( __( 'Tier %s (not found)', 'kreosus' ), id );
	}

	function stageLabel( stage ) {
		if ( 'tier' === stage.audience ) {
			/* translators: %s: a tier name with its amount. */
			return sprintf( __( '%s or higher', 'kreosus' ), tierName( stage.tier_id ) );
		}
		for ( var i = 0; i < stageOptions.length; i++ ) {
			if ( stageOptions[ i ].value === stage.audience ) {
				return stageOptions[ i ].label;
			}
		}
		return stage.audience;
	}

	function summary( audience ) {
		if ( 'custom' !== audience.visibility ) {
			for ( var i = 0; i < visibilityOptions.length; i++ ) {
				if ( visibilityOptions[ i ].value === audience.visibility ) {
					return visibilityOptions[ i ].label;
				}
			}
			return audience.visibility;
		}
		var days = 0;
		return audience.schedule
			.map( function ( stage, index ) {
				var text = stageLabel( stage );
				if ( index > 0 ) {
					/* translators: 1: who can read, 2: a number of days. */
					text = sprintf( _n( '%1$s after %2$d day', '%1$s after %2$d days', days, 'kreosus' ), text, days );
				}
				days += parseInt( stage.days || 0, 10 );
				return text;
			} )
			/* translators: list separator between schedule stages. */
			.join( __( ', then ', 'kreosus' ) );
	}

	// A valid first schedule: the highest tier (tiers come lowest first), else active supporters.
	function firstSchedule() {
		if ( data.tiers.length ) {
			return [ { audience: 'tier', tier_id: parseInt( data.tiers[ data.tiers.length - 1 ].id, 10 ) } ];
		}
		return [ { audience: 'active_supporters' } ];
	}

	function isCount( value, min, max ) {
		return 'number' === typeof value && isFinite( value ) && Math.floor( value ) === value && value >= min && value <= max;
	}

	function tierIndex( id ) {
		for ( var i = 0; i < data.tiers.length; i++ ) {
			if ( String( data.tiers[ i ].id ) === String( id ) ) {
				return i;
			}
		}
		return -1;
	}

	// Why a schedule would be refused (as Kreosus_Audience::check), or '' when it is complete.
	function scheduleProblem( schedule ) {
		var ranks = { tier: 0, active_supporters: 1, all_supporters: 2, public: 3 };
		var order = __( 'Each stage has to open the content to more people than the one before: tiers from the highest down, then active supporters, then all supporters, then everyone.', 'kreosus' );
		if ( ! schedule.length || schedule.length > MAX_STAGES ) {
			/* translators: %d: the largest number of stages. */
			return sprintf( __( 'A schedule has 1 to %d stages.', 'kreosus' ), MAX_STAGES );
		}
		var rank = -1;
		var previous = -1;
		for ( var i = 0; i < schedule.length; i++ ) {
			var stage = schedule[ i ] || {};
			if ( ! Object.prototype.hasOwnProperty.call( ranks, stage.audience ) ) {
				return __( 'Choose who can read at each stage.', 'kreosus' );
			}
			if ( 'tier' === stage.audience ) {
				if ( ! isCount( stage.tier_id, 1, Infinity ) ) {
					return __( 'Choose a tier for each tier stage.', 'kreosus' );
				}
				var index = tierIndex( stage.tier_id );
				if ( rank > 0 || ( 0 === rank && index >= 0 && previous >= 0 && index >= previous ) ) {
					return order;
				}
				previous = index;
			} else if ( ranks[ stage.audience ] <= rank ) {
				return order;
			}
			if ( i < schedule.length - 1 && ! isCount( stage.days, 1, 365 ) ) {
				/* translators: %d: the largest number of days. */
				return sprintf( __( 'Each stage but the last needs 1 to %d days.', 'kreosus' ), 365 );
			}
			rank = ranks[ stage.audience ];
		}
		return '';
	}

	function problemNotice( problem, key ) {
		return el(
			c.Notice,
			{ key: key, status: 'warning', isDismissible: false },
			/* translators: %s: what is missing in the schedule. */
			sprintf( __( 'Until the schedule is complete, no supporter can read this content: %s', 'kreosus' ), problem )
		);
	}

	function scheduleControls( audience, save ) {
		var stages = audience.schedule.length ? audience.schedule : firstSchedule();
		function change( index, field, value ) {
			var next = stages.map( function ( stage ) {
				return Object.assign( {}, stage );
			} );
			next[ index ][ field ] = value;
			if ( 'audience' === field && 'tier' !== value ) {
				delete next[ index ].tier_id;
			}
			save( next );
		}
		var rows = stages.map( function ( stage, index ) {
			var last = index === stages.length - 1;
			return el(
				'div',
				{ key: 'stage-' + index, className: 'kreosus-gate-stage' },
				el(
					'p',
					null,
					/* translators: %d: the stage number, from 1. */
					el( 'strong', null, sprintf( __( 'Stage %d', 'kreosus' ), index + 1 ) )
				),
				el( c.SelectControl, {
					label: __( 'Who can read', 'kreosus' ),
					value: stage.audience,
					options: stageOptions,
					onChange: function ( value ) {
						change( index, 'audience', value );
					},
				} ),
				'tier' === stage.audience
					? el( c.SelectControl, {
							label: __( 'Tier', 'kreosus' ),
							value: stage.tier_id ? String( stage.tier_id ) : '',
							options: tierOptions,
							onChange: function ( value ) {
								change( index, 'tier_id', value ? parseInt( value, 10 ) : undefined );
							},
					  } )
					: null,
				last
					? el( 'p', { className: 'description' }, __( 'The last stage has no end.', 'kreosus' ) )
					: el( c.TextControl, {
							type: 'number',
							min: 1,
							max: 365,
							label: __( 'Days', 'kreosus' ),
							value: stage.days ? String( stage.days ) : '',
							onChange: function ( value ) {
								change( index, 'days', value ? parseInt( value, 10 ) : undefined );
							},
					  } ),
				stages.length > 1
					? el(
							c.Button,
							{
								variant: 'link',
								isDestructive: true,
								onClick: function () {
									save(
										stages.filter( function ( unused, other ) {
											return other !== index;
										} )
									);
								},
							},
							__( 'Remove this stage', 'kreosus' )
					  )
					: null
			);
		} );
		if ( stages.length < MAX_STAGES ) {
			rows.push(
				el(
					c.Button,
					{
						key: 'add',
						variant: 'secondary',
						onClick: function () {
							save( stages.concat( [ { audience: 'public' } ] ) );
						},
					},
					__( 'Add a stage', 'kreosus' )
				)
			);
		}
		rows.unshift(
			el(
				'p',
				{ key: 'help', className: 'description' },
				__( 'Each stage lasts its days, counted from the publish date. Each stage opens the content to more people than the one before.', 'kreosus' )
			)
		);
		return rows;
	}

	wp.blocks.registerBlockType( 'kreosus/gate', {
		apiVersion: 3,
		title: __( 'Supporters only', 'kreosus' ),
		description: __( 'Blocks inside show only to the Kreosus supporters you choose. Everyone else sees a Support button.', 'kreosus' ),
		category: 'design',
		icon: 'lock',
		attributes: {
			visibility: { type: 'string', default: '' },
			schedule: { type: 'array', default: [] },
			tier: { type: 'string', default: '' },
		},
		edit: function ( props ) {
			var blockProps = be.useBlockProps( { className: 'kreosus-gate-editor' } );
			var audience = audienceOf( props.attributes );
			var problem = 'custom' === audience.visibility ? scheduleProblem( audience.schedule ) : '';
			function save( visibility, schedule ) {
				props.setAttributes( { visibility: visibility, schedule: schedule, tier: '' } );
			}
			return el(
				'div',
				blockProps,
				el(
					be.InspectorControls,
					null,
					el(
						c.PanelBody,
						{ title: __( 'Who can see this', 'kreosus' ) },
						el( c.SelectControl, {
							label: __( 'Who can read', 'kreosus' ),
							value: audience.visibility,
							options: visibilityOptions,
							onChange: function ( value ) {
								// A schedule starts with a stage that is complete, never empty.
								save( value, 'custom' === value ? ( audience.schedule.length ? audience.schedule : firstSchedule() ) : [] );
							},
						} ),
						problem ? problemNotice( problem, 'problem' ) : null,
						'custom' === audience.visibility
							? scheduleControls( audience, function ( schedule ) {
									save( 'custom', schedule );
							  } )
							: null
					)
				),
				problem ? problemNotice( problem, 'problem' ) : null,
				el(
					'p',
					{ className: 'kreosus-gate-editor-label' },
					/* translators: %s: who can see the content, for example "Active supporters". */
					sprintf( __( 'Supporters only: %s', 'kreosus' ), summary( audience ) )
				),
				el( be.InnerBlocks )
			);
		},
		save: function () {
			return el( 'div', be.useBlockProps.save(), el( be.InnerBlocks.Content ) );
		},
	} );
} )( window.wp );
