<?php
/**
 * WCDE Batch Admin — native product-edit UI + products-list column (Unit 4 of Phase B).
 *
 * Replaces an Expiry-type dropdown + repeatable date/qty batch rows on the
 * product Inventory tab (reading/writing the native wcde_batches table and _wcde_expiry_type),
 * plus a sortable, colour-coded "Expiry" column in the products list.
 *
 * Back-office module: plain English by design, wrapped for translation via the
 * 'tarkva-expiry-tracking-and-discount-engine' text domain.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Batch_Admin {

	public function __construct() {
		// Product edit screen.
		add_action( 'woocommerce_product_options_inventory_product_data', array( $this, 'product_fields' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_product' ), 20, 1 );

		// Products list Quick Edit.
		add_action( 'woocommerce_product_quick_edit_end', array( $this, 'quick_edit_fields' ) );
		add_action( 'woocommerce_product_quick_edit_save', array( $this, 'quick_edit_save' ) );

		// Products list column.
		add_filter( 'manage_edit-product_columns', array( $this, 'add_column' ) );
		add_action( 'manage_product_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_filter( 'manage_edit-product_sortable_columns', array( $this, 'sortable_column' ) );
		add_filter( 'posts_clauses', array( $this, 'sort_clauses' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'column_style' ) );

		// Per-variation batch fields.
		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'variation_fields' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation' ), 20, 2 );

		// One consolidated admin script: add/remove rows, datepickers, and grey-out of the WC stock box.
		add_action( 'admin_footer', array( $this, 'admin_js' ) );
	}

	/** Native batch UI is always shown. */
	public static function should_show() {
		return true;
	}

	private function grace_for( $type ) {
		$engine = isset( $GLOBALS['wcde_engine'] ) ? $GLOBALS['wcde_engine'] : null;
		return $engine ? $engine->grace_for( $type ) : 0;
	}

	/* ============================================================
	 * Product edit screen
	 * ============================================================ */

	public function product_fields() {
		if ( ! self::should_show() ) { return; }
		global $post;
		$pid     = (int) $post->ID;
		// Read the native stored type directly so untyped products default to None.
		$type    = get_post_meta( $pid, WCDE_Expiry_Type::META, true );
		$batches = WCDE_Batch_Store::get_batches( $pid );

		echo '<div class="options_group wcde-batch-fields">';
		echo '<input type="hidden" name="_wcde_fields_present" value="1">';

		woocommerce_wp_select( array(
			'id'          => '_wcde_expiry_type',
			'label'       => __( 'Expiry type', 'tarkva-expiry-tracking-and-discount-engine' ),
			'options'     => array(
				''            => __( '— None (not expiry-tracked) —', 'tarkva-expiry-tracking-and-discount-engine' ),
				'best_before' => __( 'Best-before', 'tarkva-expiry-tracking-and-discount-engine' ),
				'use_by'      => __( 'Use-by', 'tarkva-expiry-tracking-and-discount-engine' ),
			),
			'value'       => ( 'best_before' === $type || 'use_by' === $type ) ? $type : '',
			'desc_tip'    => true,
			'description' => __( 'Best-before is kept sellable past the printed date; use-by is pulled before it. Grace days are set globally in the Discount Engine settings.', 'tarkva-expiry-tracking-and-discount-engine' ),
		) );

		echo '<p class="form-field"><label>' . esc_html__( 'Expiry batches', 'tarkva-expiry-tracking-and-discount-engine' ) . '</label>';
		echo '<span class="description" style="display:block;margin:0 0 6px;">' . esc_html__( 'Each batch is an expiry date and the number of units carrying that date. A past date stays listed here for your reference.', 'tarkva-expiry-tracking-and-discount-engine' ) . '</span></p>';

		echo '<div class="wcde-batches-wrap" data-wcde-parent-batches="1" style="padding:0 12px 4px;">';
		echo '<p class="wcde-variable-note description" style="display:none;padding:0 12px;">' . esc_html__( 'This is a variable product — set expiry batches per variation, under the Variations tab.', 'tarkva-expiry-tracking-and-discount-engine' ) . '</p>';
		echo '<table class="widefat wcde-batches" style="max-width:440px;margin-bottom:8px"><thead><tr>'
			. '<th style="width:55%">' . esc_html__( 'Date', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th>'
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_help_tip() returns WooCommerce core markup with the tip already escaped there; kses would strip its own tooltip attributes.
			. '<th style="width:30%">' . esc_html__( 'Qty', 'tarkva-expiry-tracking-and-discount-engine' ) . ' ' . wc_help_tip( __( 'Number of units carrying this expiry date. Required — this tracks how many units expire on each date.', 'tarkva-expiry-tracking-and-discount-engine' ) ) . '</th>'
			. '<th></th></tr></thead><tbody>';
		if ( $batches ) {
			foreach ( $batches as $b ) { $this->batch_row( $b['date'], $b['qty'] ); }
		} else {
			$this->batch_row( '', '' );
		}
		echo '</tbody></table>';
		echo '<button type="button" class="button wcde-add-batch">' . esc_html__( '+ Add batch', 'tarkva-expiry-tracking-and-discount-engine' ) . '</button>';
		echo '</div>';
		echo '</div>';
	}

	/** Prints rather than returns, so the markup stays a literal format string and every dynamic
	 *  value is escaped at the point it is printed. */
	private function batch_row( $date, $qty ) {
		printf(
			'<tr><td><input type="text" class="wcde-date" name="_wcde_batch_date[]" value="%s" placeholder="YYYY-MM-DD" autocomplete="off" style="width:100%%"></td>'
			. '<td><input type="number" step="1" name="_wcde_batch_qty[]" value="%s" style="width:100%%"></td>'
			. '<td><button type="button" class="button-link wcde-remove-batch" style="color:#b32d2e;vertical-align:middle;margin-left:8px">%s</button></td></tr>',
			esc_attr( $date ), esc_attr( '' === $qty ? '' : (int) $qty ), esc_html__( 'Remove', 'tarkva-expiry-tracking-and-discount-engine' )
		);
	}

	public function variation_fields( $loop, $variation_data, $variation ) {
		if ( ! self::should_show() ) { return; }
		$vid     = (int) $variation->ID;
		$batches = WCDE_Batch_Store::get_batches( $vid );

		echo '<div class="wcde-var-fields" style="clear:both;padding:6px 0;">';
		echo '<input type="hidden" name="_wcde_var_present[' . esc_attr( $loop ) . ']" value="1">';
		printf( '<p class="form-field" style="margin:0 0 4px;"><strong>%s</strong> <span class="description">%s</span></p>', esc_html__( 'Expiry batches', 'tarkva-expiry-tracking-and-discount-engine' ), esc_html__( '(best-before/use-by is inherited from the parent product)', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '<table class="widefat wcde-batches" style="max-width:420px;margin-bottom:6px"><thead><tr>'
			. '<th style="width:55%">' . esc_html__( 'Date', 'tarkva-expiry-tracking-and-discount-engine' ) . '</th>'
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_help_tip() returns WooCommerce core markup with the tip already escaped there; kses would strip its own tooltip attributes.
			. '<th style="width:30%">' . esc_html__( 'Qty', 'tarkva-expiry-tracking-and-discount-engine' ) . ' ' . wc_help_tip( __( 'Number of units of this variation carrying this expiry date. Required.', 'tarkva-expiry-tracking-and-discount-engine' ) ) . '</th>'
			. '<th></th></tr></thead><tbody>';
		if ( $batches ) {
			foreach ( $batches as $b ) { $this->var_batch_row( $loop, $b['date'], $b['qty'] ); }
		} else {
			$this->var_batch_row( $loop, '', '' );
		}
		echo '</tbody></table>';
		printf( '<button type="button" class="button wcde-add-batch" data-loop="%s">%s</button>', esc_attr( $loop ), esc_html__( '+ Add batch', 'tarkva-expiry-tracking-and-discount-engine' ) );
		echo '</div>';
	}

	/** Prints rather than returns — see batch_row() above. */
	private function var_batch_row( $loop, $date, $qty ) {
		printf(
			'<tr><td><input type="text" class="wcde-date" name="_wcde_var_batch_date[%1$s][]" value="%2$s" placeholder="YYYY-MM-DD" autocomplete="off" style="width:100%%"></td>'
			. '<td><input type="number" step="1" name="_wcde_var_batch_qty[%1$s][]" value="%3$s" style="width:100%%"></td>'
			. '<td><button type="button" class="button-link wcde-remove-batch" style="color:#b32d2e;vertical-align:middle;margin-left:8px">%4$s</button></td></tr>',
			esc_attr( $loop ), esc_attr( $date ), esc_attr( '' === $qty ? '' : (int) $qty ), esc_html__( 'Remove', 'tarkva-expiry-tracking-and-discount-engine' )
		);
	}

	public function save_variation( $variation_id, $i ) {
		if ( ! self::should_show() ) { return; }
		if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
		if ( empty( $_POST['_wcde_var_present'][ $i ] ) ) { return; }
		$variation_id = (int) $variation_id;

		$dates = isset( $_POST['_wcde_var_batch_date'][ $i ] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['_wcde_var_batch_date'][ $i ] ) ) : array();
		$qtys  = isset( $_POST['_wcde_var_batch_qty'][ $i ] )  ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['_wcde_var_batch_qty'][ $i ] ) )  : array();

		$batches = array();
		foreach ( $dates as $k => $d ) {
			$d = sanitize_text_field( $d );
			if ( '' === trim( $d ) ) { continue; }
			$q = isset( $qtys[ $k ] ) && '' !== trim( (string) $qtys[ $k ] ) ? (int) $qtys[ $k ] : 0;
			$batches[] = array( 'date' => $d, 'qty' => $q );
		}

		WCDE_Batch_Store::set_batches( $variation_id, $batches );

		if ( ! empty( $batches ) ) {
			$product = wc_get_product( $variation_id );
			if ( $product ) {
				if ( ! $product->get_manage_stock() ) { $product->set_manage_stock( true ); $product->save(); }
				wc_update_product_stock( $product, WCDE_Batch_Store::total_qty( $variation_id ), 'set' );
			}
		}
	}

	/* ============================================================
	 * Products list Quick Edit
	 * ============================================================ */

	/**
	 * Quick Edit: expiry-type select + batches table. This renders ONE shared, hidden template
	 * that WordPress repositions over whichever row's Quick Edit link was clicked — it does not
	 * run once per product, so it starts empty; actual values are filled in by JS (see admin_js())
	 * reading the per-row data render_column() embeds below.
	 *
	 * WooCommerce only exposes woocommerce_product_quick_edit_end, which renders into the "Product
	 * data" column alongside SKU/price/stock/etc — visually cramped. The whole block is wrapped in
	 * .wcde-qe-block so admin_js() can relocate it (after the Status field, in the right-hand
	 * column) once the Quick Edit row is actually open; there's no PHP-side hook into that column.
	 */
	public function quick_edit_fields() {
		if ( ! self::should_show() ) { return; }
		?>
		<div class="wcde-qe-block" style="clear:both;padding-top:12px;">
			<h4 style="margin:1em 0 0.5em;"><?php esc_html_e( 'Batches and Expiry', 'tarkva-expiry-tracking-and-discount-engine' ); ?></h4>
			<label>
				<span class="title"><?php esc_html_e( 'Expiry type', 'tarkva-expiry-tracking-and-discount-engine' ); ?></span>
				<span class="input-text-wrap">
					<select name="_wcde_expiry_type" class="wcde-qe-type">
						<option value=""><?php esc_html_e( '— None (not expiry-tracked) —', 'tarkva-expiry-tracking-and-discount-engine' ); ?></option>
						<option value="best_before"><?php esc_html_e( 'Best-before', 'tarkva-expiry-tracking-and-discount-engine' ); ?></option>
						<option value="use_by"><?php esc_html_e( 'Use-by', 'tarkva-expiry-tracking-and-discount-engine' ); ?></option>
					</select>
				</span>
			</label>
			<div class="wcde-qe-batches-wrap" style="clear:both;margin:6px 0 4px;">
				<p class="wcde-variable-note description" style="display:none;margin:0 0 4px;"><?php esc_html_e( 'This is a variable product — set expiry batches per variation, under the Variations tab.', 'tarkva-expiry-tracking-and-discount-engine' ); ?></p>
				<table class="widefat wcde-batches" style="max-width:100%;margin-bottom:6px"><thead><tr>
					<th style="width:55%"><?php esc_html_e( 'Date', 'tarkva-expiry-tracking-and-discount-engine' ); ?></th>
					<th style="width:30%"><?php esc_html_e( 'Qty', 'tarkva-expiry-tracking-and-discount-engine' ); ?></th>
					<th></th></tr></thead><tbody></tbody></table>
				<button type="button" class="button wcde-add-batch"><?php esc_html_e( '+ Add batch', 'tarkva-expiry-tracking-and-discount-engine' ); ?></button>
			</div>
		</div>
		<?php
	}

	/** Quick Edit save — same shared persist_batches()/parse_batches_input() as save_product(). */
	public function quick_edit_save( $product ) {
		if ( ! self::should_show() ) { return; }
		if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
		if ( ! isset( $_REQUEST['_wcde_expiry_type'] ) ) { return; } // our fields weren't part of this save

		$post_id = (int) $product->get_id();
		$type    = sanitize_key( wp_unslash( $_REQUEST['_wcde_expiry_type'] ) );
		$dates   = isset( $_REQUEST['_wcde_batch_date'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_REQUEST['_wcde_batch_date'] ) ) : array();
		$qtys    = isset( $_REQUEST['_wcde_batch_qty'] )  ? array_map( 'sanitize_text_field', (array) wp_unslash( $_REQUEST['_wcde_batch_qty'] ) )  : array();

		$this->persist_batches( $post_id, $type, $this->parse_batches_input( $dates, $qtys ) );
	}

	/** Consolidated product-edit JS: add/remove rows, datepickers, grey-out WC stock box, hide parent batches for variable. */
	public function admin_js() {
		$screen = get_current_screen();
		// 'product' = the single product edit screen; 'edit-product' = the products list screen,
		// which is where Quick Edit actually lives — without it, Quick Edit's fields render (via
		// quick_edit_fields()) but none of this script's behaviour (add/remove rows, population,
		// grey-out) ever loads.
		if ( ! $screen || ! in_array( $screen->id, array( 'product', 'edit-product' ), true ) || ! self::should_show() ) { return; }
		$i18n_remove = __( 'Remove', 'tarkva-expiry-tracking-and-discount-engine' );
		$i18n_managed_by_batches = __( 'Managed by expiry batches.', 'tarkva-expiry-tracking-and-discount-engine' );
		/**
		 * Year span offered by the batch datepicker, relative to the current year.
		 *
		 * Deliberately very wide. jQuery UI clamps a hand-typed year back into this range, so a
		 * narrow span does not merely shorten a dropdown -- it silently rewrites a date the merchant
		 * typed on purpose. Nothing else anywhere constrains an expiry date: normalize_date() accepts
		 * any four-digit year and the column is a MySQL DATE, so this is the only ceiling that
		 * exists, and it should never be the reason a real date cannot be entered.
		 *
		 * A range is unavoidable rather than chosen -- changeYear renders a <select>, which has to be
		 * finite. Backwards covers importing or correcting historical records; forwards covers
		 * genuinely long-dated goods. Widen further with this filter if either is ever not enough.
		 */
		$year_range = (string) apply_filters( 'wcde_datepicker_year_range', '-30:+50' );
		// Output buffering, not a string literal -- raw template output is never scanned for PHP
		// variables, so this script's pervasive jQuery '$' shorthand ($btn, $el, $tb, ...) passes
		// through untouched, while the i18n values below can still be echoed inline through
		// esc_js() at the exact point they're used.
		ob_start();
		?>
jQuery(function($){
			function initPickers(ctx){
				if(!$.fn.datepicker){return;}
				$(ctx).find('.wcde-date').not('.hasDatepicker').datepicker({dateFormat:'yy-mm-dd',changeMonth:true,changeYear:true,yearRange:'<?php echo esc_js( $year_range ); ?>'});
			}
			function rowHtml(names){
				return '<tr><td><input type="text" class="wcde-date" name="'+names.d+'" value="" placeholder="YYYY-MM-DD" autocomplete="off" style="width:100%"></td>'
					+ '<td><input type="number" step="1" name="'+names.q+'" value="" style="width:100%"></td>'
					+ '<td><button type="button" class="button-link wcde-remove-batch" style="color:#b32d2e;vertical-align:middle;margin-left:8px"><?php echo esc_js( $i18n_remove ); ?></button></td></tr>';
			}
			// Add / remove batch rows (parent + variations, delegated).
			$(document).on('click','.wcde-add-batch',function(){
				var $btn=$(this), loop=$btn.data('loop');
				var names = (loop===undefined)
					? {d:'_wcde_batch_date[]', q:'_wcde_batch_qty[]'}
					: {d:'_wcde_var_batch_date['+loop+'][]', q:'_wcde_var_batch_qty['+loop+'][]'};
				var $tb=$btn.closest('.wcde-batch-fields, .wcde-var-fields, .wcde-qe-batches-wrap').find('.wcde-batches tbody');
				var $row=$(rowHtml(names)); $tb.append($row); initPickers($row);
			});
			$(document).on('click','.wcde-remove-batch',function(){ $(this).closest('tr').remove(); });
			$(document).on('focus','.wcde-date',function(){ initPickers(this.parentNode); });
			initPickers(document);

			// Grey-out the WooCommerce stock box + hide parent batch table for variable products.
			function lock(el,on){
				var $el=$(el);
				$el.prop('readonly',on).css({background:on?'#f0f0f1':'',color:on?'#666':''});
			}
			function noteAfter($el,id,text){
				if(!$('#'+id).length){ $el.after('<span id="'+id+'" class="description" style="display:block">'+text+'</span>'); }
			}
			function syncParent(){
				var t=$('#_wcde_expiry_type').val();
				var tracked=(t==='best_before'||t==='use_by');
				var isVariable=($('#product-type').val()==='variable');
				// Parent stock box: lock when tracked & not variable (variable has no own stock).
				var $stock=$('#_stock');
				if($stock.length){ lock($stock, tracked && !isVariable); if(tracked && !isVariable){ noteAfter($stock,'wcde-stock-note','<?php echo esc_js( $i18n_managed_by_batches ); ?>'); } else { $('#wcde-stock-note').remove(); } }
				// Parent batch table vs "set per variation" note.
				$('[data-wcde-parent-batches] table, [data-wcde-parent-batches] .wcde-add-batch').toggle(!isVariable);
				$('.wcde-variable-note').toggle(isVariable && tracked);
			}
			$(document).on('change','#_wcde_expiry_type, #product-type',syncParent);
			syncParent();

			// Lock variation stock boxes when parent is tracked (batches drive them).
			function lockVariations(){
				var tracked=($('#_wcde_expiry_type').val()==='best_before'||$('#_wcde_expiry_type').val()==='use_by');
				$('input[id^="variable_stock"]').each(function(){ lock(this,tracked); });
			}
			$(document).on('woocommerce_variations_loaded woocommerce_variations_added',lockVariations);
			lockVariations();

			// Quick Edit: populate from the hidden per-row data (see render_column()), detect
			// variable products via WooCommerce's own #woocommerce_inline_{ID} marker (the same
			// signal its own quick-edit.js uses for simple-vs-variable field visibility), and
			// re-run the grey-out logic scoped to this Quick Edit row.
			function qeIsVariable(postId){
				return $('#woocommerce_inline_'+postId).find('.product_type').text()==='variable';
			}
			function qeSync($editRow,postId){
				var type=$editRow.find('select.wcde-qe-type').val();
				var tracked=(type==='best_before'||type==='use_by');
				var isVariable=qeIsVariable(postId);
				var $stock=$editRow.find('input[name="_stock"]');
				if($stock.length){ lock($stock, tracked && !isVariable); }
				$editRow.find('.wcde-qe-batches-wrap table, .wcde-qe-batches-wrap .wcde-add-batch').toggle(!isVariable);
				$editRow.find('.wcde-variable-note').toggle(isVariable && tracked);
			}
			$('#the-list').on('click','.editinline',function(){
				var $row=$(this).closest('tr');
				var rowId=$row.attr('id');
				if(!rowId){ return; }
				var postId=rowId.replace('post-','');
				var $data=$row.find('.wcde-qe-data');
				var type=$data.data('type')||'';
				var batches=$data.data('batches');
				if(!$.isArray(batches)){ batches=[]; }
				var names={d:'_wcde_batch_date[]', q:'_wcde_batch_qty[]'};

				// WordPress moves its shared #inline-edit row into place as part of this same
				// click; give it a moment to land before we populate it.
				setTimeout(function(){
					var $editRow=$('#edit-'+postId);
					if(!$editRow.length){ return; }

					// Relocate the whole block next to Status (right-hand column) — it renders
					// inside the cramped "Product data" column by default, since that's the only
					// column WooCommerce's own quick-edit hook renders into.
					var $statusSelect=$editRow.find('select[name="_status"]');
					if($statusSelect.length){
						var $anchor=$statusSelect.closest('label');
						if(!$anchor.length){ $anchor=$statusSelect.parent(); }
						$anchor.after($editRow.find('.wcde-qe-block'));
					}

					$editRow.find('select.wcde-qe-type').val((type==='best_before'||type==='use_by')?type:'');

					var $tbody=$editRow.find('.wcde-qe-batches-wrap .wcde-batches tbody');
					$tbody.empty();
					$.each(batches,function(i,b){
						var $r=$(rowHtml(names));
						$r.find('.wcde-date').val(b.date);
						$r.find('[name="_wcde_batch_qty[]"]').val(b.qty);
						$tbody.append($r);
					});
					if(!batches.length){ $tbody.append(rowHtml(names)); }
					initPickers($editRow);

					qeSync($editRow,postId);
				},100);
			});
			$(document).on('change','select.wcde-qe-type',function(){
				var $editRow=$(this).closest('.inline-edit-row');
				var rowId=$editRow.attr('id');
				if(!rowId){ return; }
				qeSync($editRow, rowId.replace('edit-',''));
			});
		});
		<?php
		$js = ob_get_clean();
		// 'jquery' only, matching this script's own actual requirement -- jquery-ui-datepicker's
		// availability was never a hard dependency before (the script already checks
		// `if(!$.fn.datepicker)` defensively), so not declaring it here preserves that exact
		// behavior rather than newly forcing it to load.
		wp_register_script( 'wcde-batch-admin-js', false, array( 'jquery' ), WCDE_VERSION, true );
		wp_enqueue_script( 'wcde-batch-admin-js' );
		wp_add_inline_script( 'wcde-batch-admin-js', $js );
	}

	public function save_product( $post_id ) {
		if ( ! self::should_show() ) { return; }
		if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
		// Only act when our form fields were actually submitted (guards any other save path that
		// doesn't include them, e.g. a bulk/programmatic save). Quick Edit has its own separate
		// hook/method below, not this one.
		if ( empty( $_POST['_wcde_fields_present'] ) ) { return; }

		$post_id = (int) $post_id;
		$type    = isset( $_POST['_wcde_expiry_type'] ) ? sanitize_key( wp_unslash( $_POST['_wcde_expiry_type'] ) ) : '';
		$dates   = isset( $_POST['_wcde_batch_date'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['_wcde_batch_date'] ) ) : array();
		$qtys    = isset( $_POST['_wcde_batch_qty'] )  ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['_wcde_batch_qty'] ) )  : array();

		$this->persist_batches( $post_id, $type, $this->parse_batches_input( $dates, $qtys ) );
	}

	/** Parse raw date/qty submission arrays into a clean batches array. Shared by the full edit
	 *  screen and Quick Edit, which both submit the same field shape. */
	private function parse_batches_input( array $dates, array $qtys ) {
		$batches = array();
		foreach ( $dates as $i => $d ) {
			$d = sanitize_text_field( $d );
			if ( '' === trim( $d ) ) { continue; }
			$q = isset( $qtys[ $i ] ) && '' !== trim( (string) $qtys[ $i ] ) ? (int) $qtys[ $i ] : 0;
			$batches[] = array( 'date' => $d, 'qty' => $q );
		}
		return $batches;
	}

	/**
	 * Persist an expiry type + batch list for a product, syncing WooCommerce stock the same way
	 * regardless of which screen (full edit or Quick Edit) submitted it. The actual logic lives in
	 * WCDE_Batch_Store::save_type_and_batches() so CSV import (Pro) can call the exact same
	 * implementation without depending on this admin-UI class.
	 */
	private function persist_batches( $post_id, $type, array $batches ) {
		WCDE_Batch_Store::save_type_and_batches( $post_id, $type, $batches );
	}

	/* ============================================================
	 * Products-list column
	 * ============================================================ */

	public function add_column( $columns ) {
		if ( ! self::should_show() ) { return $columns; }
		$columns['wcde_expiry'] = __( 'Expiry', 'tarkva-expiry-tracking-and-discount-engine' ); // append at the far right
		return $columns;
	}

	public function column_style() {
		if ( ! self::should_show() ) { return; }
		$screen = get_current_screen();
		if ( ! $screen || 'edit-product' !== $screen->id ) { return; }
		wp_register_style( 'wcde-batch-admin-inline', false, array(), WCDE_VERSION );
		wp_enqueue_style( 'wcde-batch-admin-inline' );
		wp_add_inline_style( 'wcde-batch-admin-inline', '.wp-list-table .column-wcde_expiry{width:120px;white-space:nowrap;}' );
	}

	public function render_column( $column, $post_id ) {
		if ( 'wcde_expiry' !== $column || ! self::should_show() ) { return; }
		$post_id = (int) $post_id;
		$type    = get_post_meta( $post_id, WCDE_Expiry_Type::META, true );

		// Quick Edit data for this row, emitted regardless of whether there's anything to show in
		// the visible column below — Quick Edit needs the FULL batch list (including past-dated
		// entries kept only for reference), not just live/in-stock ones. get_batches() is cached
		// per-request, so get_live_batches() just below reuses this same query, no extra cost.
		printf(
			'<span class="hidden wcde-qe-data" data-type="%s" data-batches="%s"></span>',
			esc_attr( ( 'best_before' === $type || 'use_by' === $type ) ? $type : '' ),
			esc_attr( wp_json_encode( WCDE_Batch_Store::get_batches( $post_id ) ) )
		);

		$live = WCDE_Batch_Store::get_live_batches( $post_id );
		if ( ! $live ) {
			echo '&mdash;';
			return;
		}

		// Each batch gets its OWN color from its OWN date -- a product can have several live
		// batches at once with very different urgency (e.g. one already past its deadline, another
		// a year out), so a single color computed from just the earliest batch and applied to every
		// line would misrepresent every batch except that one.
		$type_label = ( 'use_by' === $type ) ? __( 'Use-by', 'tarkva-expiry-tracking-and-discount-engine' ) : ( ( 'best_before' === $type ) ? __( 'Best before', 'tarkva-expiry-tracking-and-discount-engine' ) : '' );

		$lines = array();
		foreach ( $live as $b ) {
			$eu = ( new DateTime( $b['date'] ) )->format( 'd.m.Y' );
			$colour = '';
			if ( 'best_before' === $type || 'use_by' === $type ) {
				$days = WCDE_Dates::days_until( $b['date'], $this->grace_for( $type ) );
				if ( $days < 0 )       { $colour = 'color:#b32d2e;font-weight:600;'; } // past sellable deadline
				elseif ( $days <= 14 ) { $colour = 'color:#d98319;font-weight:600;'; } // near the sellable deadline
			}
			// Hover title: "Best before: DD.MM.YYYY" / "Use-by: DD.MM.YYYY" -- lets an admin tell
			// which type a given batch is at a glance, without leaving the products list.
			$title = $type_label ? ' title="' . esc_attr( $type_label . ': ' . $eu ) . '"' : '';
			$lines[] = sprintf( '<span style="%s"%s>%d&times; %s</span>', esc_attr( $colour ), $title, (int) $b['qty'], esc_html( $eu ) );
		}
		printf( '<span style="white-space:nowrap">%s</span>', wp_kses( implode( '<br>', $lines ), wcde_ui_allowed_html() ) );
	}

	public function sortable_column( $columns ) {
		if ( self::should_show() ) { $columns['wcde_expiry'] = 'wcde_expiry'; }
		return $columns;
	}

	/** Sort by earliest live batch date via a join (no denormalized sort-key meta to maintain). */
	public function sort_clauses( $clauses, $query ) {
		if ( ! is_admin() || ! $query->is_main_query() ) { return $clauses; }
		if ( 'product' !== $query->get( 'post_type' ) ) { return $clauses; }
		if ( 'wcde_expiry' !== $query->get( 'orderby' ) ) { return $clauses; }

		global $wpdb;
		$order = ( 'DESC' === strtoupper( (string) $query->get( 'order' ) ) ) ? 'DESC' : 'ASC';
		$bt    = WCDE_Batch_Store::batches_table();

		// A posts_clauses fragment is spliced into WP_Query's own query, so it cannot go through
		// $wpdb->prepare() the way a standalone query can.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- posts_clauses fragment, not a standalone query; $bt is $wpdb->prefix . 'wcde_batches' and $order is one of two literals chosen just above.
		$clauses['join']    .= " LEFT JOIN ( SELECT product_id, MIN(expiry_date) AS wcde_fd
			FROM {$bt} WHERE qty > 0 GROUP BY product_id ) wcde_front
			ON wcde_front.product_id = {$wpdb->posts}.ID ";
		// Products with no live batch sort last in both directions.
		$clauses['orderby']  = " (wcde_front.wcde_fd IS NULL) ASC, wcde_front.wcde_fd {$order} ";
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $clauses;
	}
}

if ( is_admin() ) {
	new WCDE_Batch_Admin();
}