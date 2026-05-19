<?php
/**
 * Plugin Name: CDB 新規登録企業 統計ダッシュボード
 * Description: 新規登録企業の統計をダッシュボード表示するショートコード [cdb_new_companies_stats] を提供します。KPI / 都道府県別ランキング / 法人種別構成比 / 日別推移を1ページにまとめます。
 * Version: 1.0.0
 * Author: CDB
 *
 * 【特徴】
 *  - 既存プラグイン CDB_New_Companies_Shortcode と同じmetaキー・キャッシュ方針
 *  - 集計クエリはすべて GROUP BY で1〜2本に集約（N+1ゼロ）
 *  - Chart.js は CDN から、ショートコードがあるページのみ読み込み
 *  - 24時間Transientキャッシュ + 投稿保存時に自動クリア
 *
 * 【推奨インデックス】（既存プラグインと共通）
 *  ALTER TABLE wp_postmeta
 *    ADD INDEX idx_cdb_assignment_date (meta_key(40), meta_value(10));
 *
 * 使い方:
 *   [cdb_new_companies_stats]
 *   [cdb_new_companies_stats post_type="company,company2"]
 *   [cdb_new_companies_stats top_n="10" trend_days="30"]
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class CDB_New_Companies_Stats_Shortcode {

  const SC             = 'cdb_new_companies_stats';
  const CACHE_TTL      = 86400; // 24時間
  const CHART_JS_URL   = 'https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js';

  // メタキー（既存プラグインと共通）
  const META_ASSIGNMENT_DATE = '_cdb_assignment_date';
  const META_PREF_NAME       = '_cdb_prefecture_name';
  const META_KIND            = '_cdb_kind';

  // 法人種別コード → ラベル
  private static $kind_map = [
    '101' => '国の機関',      '201' => '地方公共団体',
    '301' => '株式会社',      '302' => '有限会社',
    '303' => '合名会社',      '304' => '合資会社',
    '305' => '合同会社',      '399' => 'その他の設立登記法人',
    '401' => '外国会社等',    '499' => 'その他',
  ];

  // 法人種別ごとの色（Chart.js 用）
  private static $kind_colors = [
    '301' => '#2563eb', // 株式会社
    '305' => '#10b981', // 合同会社
    '302' => '#8b5cf6', // 有限会社
    '303' => '#f59e0b', // 合名会社
    '304' => '#f97316', // 合資会社
    '399' => '#64748b',
    '401' => '#ec4899',
    '499' => '#94a3b8',
    '101' => '#475569',
    '201' => '#0891b2',
  ];

  public static function init() {
    add_shortcode( self::SC, [ __CLASS__, 'render' ] );
    add_action( 'wp_enqueue_scripts', [ __CLASS__, 'maybe_enqueue_assets' ] );
    // 投稿保存時にキャッシュをクリア
    add_action( 'save_post_company',  [ __CLASS__, 'flush_cache' ] );
    add_action( 'save_post_company2', [ __CLASS__, 'flush_cache' ] );
  }

  /* ── キャッシュバージョン管理（既存プラグインと独立） ── */
  public static function flush_cache() {
    $ver = (int) get_option( 'cdb_ncs_cache_ver', 1 );
    update_option( 'cdb_ncs_cache_ver', $ver + 1, false );
  }
  private static function cache_ver(): int {
    return (int) get_option( 'cdb_ncs_cache_ver', 1 );
  }
  private static function cache_key( string $sig ): string {
    return 'cdb_ncs_' . self::cache_ver() . '_' . md5( $sig );
  }

  /* ── アセット読み込み ── */
  public static function maybe_enqueue_assets() {
    global $post;
    if ( is_a( $post, 'WP_Post' ) && has_shortcode( $post->post_content, self::SC ) ) {
      wp_enqueue_script(
        'cdb-ncs-chartjs',
        self::CHART_JS_URL,
        [],
        '4.4.1',
        true
      );
      add_action( 'wp_head', [ __CLASS__, 'print_styles' ], 20 );
    }
  }

  public static function print_styles() {
    ?>
    <style id="cdb-ncs-style">
    .cdb-ncs-wrap {
      font-family: -apple-system, BlinkMacSystemFont, 'Hiragino Sans', 'Meiryo', sans-serif;
      max-width: 100%;
      color: #0f172a;
    }
    .cdb-ncs-section { margin-bottom: 36px; }
    .cdb-ncs-section-title {
      font-size: 18px; font-weight: 700; color: #0f172a;
      margin: 0 0 14px; padding-left: 12px;
      border-left: 4px solid #2563eb;
    }

    /* KPIカード */
    .cdb-ncs-kpi-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
      gap: 14px;
    }
    .cdb-ncs-kpi-card {
      background: #fff;
      border: 1px solid #e2e8f0;
      border-radius: 12px;
      padding: 18px 20px;
      box-shadow: 0 1px 4px rgba(0,0,0,.06);
      position: relative; overflow: hidden;
      transition: box-shadow .2s, transform .15s;
    }
    .cdb-ncs-kpi-card:hover {
      box-shadow: 0 6px 20px rgba(37,99,235,.13);
      transform: translateY(-2px);
    }
    .cdb-ncs-kpi-card::before {
      content: ''; position: absolute;
      top: 0; left: 0; right: 0; height: 4px;
      background: linear-gradient(90deg, #2563eb, #7c3aed);
    }
    .cdb-ncs-kpi-card.kpi-today::before    { background: linear-gradient(90deg, #ef4444, #f97316); }
    .cdb-ncs-kpi-card.kpi-week::before     { background: linear-gradient(90deg, #2563eb, #06b6d4); }
    .cdb-ncs-kpi-card.kpi-month::before    { background: linear-gradient(90deg, #7c3aed, #ec4899); }
    .cdb-ncs-kpi-card.kpi-total::before    { background: linear-gradient(90deg, #10b981, #14b8a6); }

    .cdb-ncs-kpi-label {
      font-size: 12px; color: #64748b; font-weight: 600;
      letter-spacing: .5px; margin-bottom: 6px;
    }
    .cdb-ncs-kpi-value {
      font-size: 30px; font-weight: 800; color: #0f172a;
      line-height: 1.1; letter-spacing: -1px;
    }
    .cdb-ncs-kpi-value .unit {
      font-size: 14px; font-weight: 600; color: #64748b; margin-left: 4px;
    }
    .cdb-ncs-kpi-sub {
      font-size: 12px; color: #94a3b8; margin-top: 8px;
    }
    .cdb-ncs-kpi-delta {
      display: inline-block; font-size: 11px; font-weight: 700;
      padding: 2px 8px; border-radius: 99px; margin-left: 6px;
    }
    .cdb-ncs-kpi-delta.up   { background: #dcfce7; color: #166534; }
    .cdb-ncs-kpi-delta.down { background: #fee2e2; color: #991b1b; }
    .cdb-ncs-kpi-delta.flat { background: #f1f5f9; color: #475569; }

    /* チャート行 */
    .cdb-ncs-charts-row {
      display: grid;
      grid-template-columns: 1.4fr 1fr;
      gap: 18px;
    }
    @media (max-width: 768px) {
      .cdb-ncs-charts-row { grid-template-columns: 1fr; }
    }
    .cdb-ncs-chart-card {
      background: #fff;
      border: 1px solid #e2e8f0;
      border-radius: 12px;
      padding: 18px 20px;
      box-shadow: 0 1px 4px rgba(0,0,0,.06);
    }
    .cdb-ncs-chart-title {
      font-size: 14px; font-weight: 700; color: #334155;
      margin: 0 0 4px;
    }
    .cdb-ncs-chart-sub {
      font-size: 11px; color: #94a3b8; margin: 0 0 12px;
    }
    .cdb-ncs-chart-canvas-wrap {
      position: relative;
      height: 340px;
    }
    .cdb-ncs-chart-canvas-wrap.short { height: 280px; }

    /* 凡例リスト（種別） */
    .cdb-ncs-legend {
      display: flex; flex-wrap: wrap; gap: 8px 14px;
      margin-top: 12px; font-size: 12px;
    }
    .cdb-ncs-legend-item {
      display: inline-flex; align-items: center; gap: 6px;
      color: #475569;
    }
    .cdb-ncs-legend-dot {
      width: 10px; height: 10px; border-radius: 99px;
      display: inline-block;
    }
    .cdb-ncs-legend-count {
      color: #94a3b8; font-size: 11px;
    }

    /* 空データ */
    .cdb-ncs-empty {
      text-align: center; padding: 40px 16px;
      color: #94a3b8; font-size: 14px;
    }

    .cdb-ncs-cache-note {
      font-size: 11px; color: #cbd5e1; text-align: right;
      margin-top: 8px;
    }
    </style>
    <?php
  }

  /* ── メイン描画 ── */
  public static function render( $atts ) {
    $atts = shortcode_atts( [
      'post_type'   => 'company,company2',
      'top_n'       => 10,   // 都道府県ランキングの上位件数
      'trend_days'  => 30,   // 推移グラフの日数
    ], $atts, self::SC );

    $post_types = array_filter( array_map( 'trim', explode( ',', $atts['post_type'] ) ) );
    if ( empty( $post_types ) ) $post_types = [ 'company', 'company2' ];
    $top_n      = max( 5, min( 47, (int) $atts['top_n'] ) );
    $trend_days = max( 7, min( 90, (int) $atts['trend_days'] ) );

    // キャッシュキー
    $sig = wp_json_encode( [ $post_types, $top_n, $trend_days, date_i18n( 'Y-m-d' ) ] );
    $key = self::cache_key( $sig );

    $data = get_transient( $key );
    if ( ! is_array( $data ) ) {
      $data = self::build_stats( $post_types, $top_n, $trend_days );
      set_transient( $key, $data, self::CACHE_TTL );
    }

    return self::render_html( $data, $trend_days );
  }

  /* ══════════════════════════════════════════════════════
     ▼ 統計データ構築
  ══════════════════════════════════════════════════════ */
  private static function build_stats( array $post_types, int $top_n, int $trend_days ): array {
    $today      = date_i18n( 'Y-m-d' );
    $d7_ago     = date_i18n( 'Y-m-d', strtotime( '-6 days' ) );   // 今日含めて7日
    $d30_ago    = date_i18n( 'Y-m-d', strtotime( '-29 days' ) );  // 今日含めて30日
    $prev7_to   = date_i18n( 'Y-m-d', strtotime( '-7 days' ) );
    $prev7_from = date_i18n( 'Y-m-d', strtotime( '-13 days' ) );
    $trend_from = date_i18n( 'Y-m-d', strtotime( '-' . ( $trend_days - 1 ) . ' days' ) );

    return [
      'generated_at'   => current_time( 'Y-m-d H:i' ),
      'today'          => $today,
      'kpi_today'      => self::count_in_range( $post_types, $today, $today ),
      'kpi_week'       => self::count_in_range( $post_types, $d7_ago, $today ),
      'kpi_month'      => self::count_in_range( $post_types, $d30_ago, $today ),
      'kpi_total'      => self::count_total( $post_types ),
      'kpi_prev_week'  => self::count_in_range( $post_types, $prev7_from, $prev7_to ),
      'pref_top'       => self::aggregate_pref( $post_types, $d30_ago, $today, $top_n ),
      'kind_breakdown' => self::aggregate_kind( $post_types, $d30_ago, $today ),
      'trend'          => self::aggregate_trend( $post_types, $trend_from, $today ),
      'trend_from'     => $trend_from,
    ];
  }

  /* ── 期間内件数 ── */
  private static function count_in_range( array $post_types, string $from, string $to ): int {
    global $wpdb;
    $pt_ph = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
    $sql = $wpdb->prepare(
      "SELECT COUNT(*)
       FROM {$wpdb->postmeta} pm
       INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
       WHERE pm.meta_key = %s
         AND pm.meta_value BETWEEN %s AND %s
         AND p.post_type IN ($pt_ph)
         AND p.post_status = 'publish'",
      array_merge( [ self::META_ASSIGNMENT_DATE, $from, $to ], $post_types )
    );
    return (int) $wpdb->get_var( $sql );
  }

  /* ── DB総企業数（指定日メタを持つ公開済み投稿） ── */
  private static function count_total( array $post_types ): int {
    global $wpdb;
    $pt_ph = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
    $sql = $wpdb->prepare(
      "SELECT COUNT(DISTINCT p.ID)
       FROM {$wpdb->posts} p
       INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
       WHERE p.post_type IN ($pt_ph)
         AND p.post_status = 'publish'",
      array_merge( [ self::META_ASSIGNMENT_DATE ], $post_types )
    );
    return (int) $wpdb->get_var( $sql );
  }

  /* ── 都道府県別集計 ── */
  private static function aggregate_pref( array $post_types, string $from, string $to, int $top_n ): array {
    global $wpdb;
    $pt_ph = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
    // 期間内に該当する投稿IDの都道府県メタをJOINして集計
    $sql = $wpdb->prepare(
      "SELECT pref.meta_value AS pref_name, COUNT(*) AS cnt
       FROM {$wpdb->postmeta} pm
       INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
       INNER JOIN {$wpdb->postmeta} pref
              ON pref.post_id = pm.post_id
             AND pref.meta_key = %s
       WHERE pm.meta_key = %s
         AND pm.meta_value BETWEEN %s AND %s
         AND p.post_type IN ($pt_ph)
         AND p.post_status = 'publish'
         AND pref.meta_value <> ''
       GROUP BY pref.meta_value
       ORDER BY cnt DESC, pref.meta_value ASC
       LIMIT %d",
      array_merge(
        [ self::META_PREF_NAME, self::META_ASSIGNMENT_DATE, $from, $to ],
        $post_types,
        [ $top_n ]
      )
    );
    $rows = $wpdb->get_results( $sql, ARRAY_A );
    $out = [];
    foreach ( (array) $rows as $r ) {
      $out[] = [ 'label' => $r['pref_name'], 'count' => (int) $r['cnt'] ];
    }
    return $out;
  }

  /* ── 法人種別集計 ── */
  private static function aggregate_kind( array $post_types, string $from, string $to ): array {
    global $wpdb;
    $pt_ph = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
    $sql = $wpdb->prepare(
      "SELECT kind.meta_value AS kind_code, COUNT(*) AS cnt
       FROM {$wpdb->postmeta} pm
       INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
       INNER JOIN {$wpdb->postmeta} kind
              ON kind.post_id = pm.post_id
             AND kind.meta_key = %s
       WHERE pm.meta_key = %s
         AND pm.meta_value BETWEEN %s AND %s
         AND p.post_type IN ($pt_ph)
         AND p.post_status = 'publish'
       GROUP BY kind.meta_value
       ORDER BY cnt DESC",
      array_merge(
        [ self::META_KIND, self::META_ASSIGNMENT_DATE, $from, $to ],
        $post_types
      )
    );
    $rows = $wpdb->get_results( $sql, ARRAY_A );
    $out = [];
    foreach ( (array) $rows as $r ) {
      $code  = trim( (string) $r['kind_code'] );
      $label = self::$kind_map[ $code ] ?? ( $code !== '' ? '法人種別コード ' . $code : '未分類' );
      $color = self::$kind_colors[ $code ] ?? '#94a3b8';
      $out[] = [
        'code'  => $code,
        'label' => $label,
        'color' => $color,
        'count' => (int) $r['cnt'],
      ];
    }
    return $out;
  }

  /* ── 日別推移 ── */
  private static function aggregate_trend( array $post_types, string $from, string $to ): array {
    global $wpdb;
    $pt_ph = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
    $sql = $wpdb->prepare(
      "SELECT pm.meta_value AS day, COUNT(*) AS cnt
       FROM {$wpdb->postmeta} pm
       INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
       WHERE pm.meta_key = %s
         AND pm.meta_value BETWEEN %s AND %s
         AND p.post_type IN ($pt_ph)
         AND p.post_status = 'publish'
       GROUP BY pm.meta_value
       ORDER BY pm.meta_value ASC",
      array_merge( [ self::META_ASSIGNMENT_DATE, $from, $to ], $post_types )
    );
    $rows = $wpdb->get_results( $sql, ARRAY_A );

    // 日付ごとのマップに変換し、空日は0で埋める
    $map = [];
    foreach ( (array) $rows as $r ) {
      $map[ $r['day'] ] = (int) $r['cnt'];
    }
    $out = [];
    $cur = strtotime( $from );
    $end = strtotime( $to );
    while ( $cur <= $end ) {
      $d = date( 'Y-m-d', $cur );
      $out[] = [ 'date' => $d, 'count' => $map[ $d ] ?? 0 ];
      $cur += 86400;
    }
    return $out;
  }

  /* ══════════════════════════════════════════════════════
     ▼ HTML出力
  ══════════════════════════════════════════════════════ */
  private static function render_html( array $d, int $trend_days ): string {
    // 前週比デルタ
    $delta_html = self::delta_html( $d['kpi_week'], $d['kpi_prev_week'] );

    // KPIブロック
    $kpi = '<div class="cdb-ncs-kpi-grid">'
         . self::kpi_card( '本日の新規',     $d['kpi_today'], '社', '指定日: ' . esc_html( $d['today'] ), '', 'kpi-today' )
         . self::kpi_card( '直近7日',        $d['kpi_week'],  '社', '前週比', $delta_html, 'kpi-week' )
         . self::kpi_card( '直近30日',       $d['kpi_month'], '社', 'ローリング集計', '', 'kpi-month' )
         . self::kpi_card( 'データベース総数', $d['kpi_total'], '社', '全期間累計', '', 'kpi-total' )
         . '</div>';

    // 都道府県横棒
    $pref_labels = wp_json_encode( array_column( $d['pref_top'], 'label' ) );
    $pref_counts = wp_json_encode( array_column( $d['pref_top'], 'count' ) );
    $has_pref    = ! empty( $d['pref_top'] );

    // 法人種別ドーナツ
    $kind_labels = wp_json_encode( array_column( $d['kind_breakdown'], 'label' ) );
    $kind_counts = wp_json_encode( array_column( $d['kind_breakdown'], 'count' ) );
    $kind_colors = wp_json_encode( array_column( $d['kind_breakdown'], 'color' ) );
    $has_kind    = ! empty( $d['kind_breakdown'] );

    // 種別凡例
    $legend_html = '';
    if ( $has_kind ) {
      $legend_html .= '<div class="cdb-ncs-legend">';
      foreach ( $d['kind_breakdown'] as $k ) {
        $legend_html .= '<span class="cdb-ncs-legend-item">'
                      . '<span class="cdb-ncs-legend-dot" style="background:' . esc_attr( $k['color'] ) . '"></span>'
                      . esc_html( $k['label'] )
                      . ' <span class="cdb-ncs-legend-count">' . number_format( $k['count'] ) . '</span>'
                      . '</span>';
      }
      $legend_html .= '</div>';
    }

    // 推移
    $trend_labels = wp_json_encode( array_map( function( $r ) {
      // "01/15" のような短縮表記
      return date( 'n/j', strtotime( $r['date'] ) );
    }, $d['trend'] ) );
    $trend_counts = wp_json_encode( array_column( $d['trend'], 'count' ) );
    $has_trend    = ! empty( $d['trend'] );

    // 一意ID（複数配置に備える）
    $uid = 'cdb-ncs-' . substr( md5( uniqid( '', true ) ), 0, 8 );

    ob_start();
    ?>
    <div class="cdb-ncs-wrap" id="<?php echo esc_attr( $uid ); ?>">

      <!-- KPIセクション -->
      <div class="cdb-ncs-section">
        <h3 class="cdb-ncs-section-title">📊 サマリー</h3>
        <?php echo $kpi; ?>
      </div>

      <!-- 都道府県 + 種別 -->
      <div class="cdb-ncs-section">
        <h3 class="cdb-ncs-section-title">🗾 直近30日の登録動向</h3>
        <div class="cdb-ncs-charts-row">
          <div class="cdb-ncs-chart-card">
            <h4 class="cdb-ncs-chart-title">都道府県別ランキング</h4>
            <p class="cdb-ncs-chart-sub">直近30日の新規登録数（上位）</p>
            <?php if ( $has_pref ) : ?>
              <div class="cdb-ncs-chart-canvas-wrap">
                <canvas id="<?php echo esc_attr( $uid ); ?>-pref"></canvas>
              </div>
            <?php else : ?>
              <div class="cdb-ncs-empty">データがありません</div>
            <?php endif; ?>
          </div>

          <div class="cdb-ncs-chart-card">
            <h4 class="cdb-ncs-chart-title">法人種別の構成比</h4>
            <p class="cdb-ncs-chart-sub">直近30日の登録ベース</p>
            <?php if ( $has_kind ) : ?>
              <div class="cdb-ncs-chart-canvas-wrap short">
                <canvas id="<?php echo esc_attr( $uid ); ?>-kind"></canvas>
              </div>
              <?php echo $legend_html; ?>
            <?php else : ?>
              <div class="cdb-ncs-empty">データがありません</div>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <!-- 日別推移 -->
      <div class="cdb-ncs-section">
        <h3 class="cdb-ncs-section-title">📈 日別登録数の推移（直近<?php echo (int) $trend_days; ?>日）</h3>
        <div class="cdb-ncs-chart-card">
          <?php if ( $has_trend ) : ?>
            <div class="cdb-ncs-chart-canvas-wrap">
              <canvas id="<?php echo esc_attr( $uid ); ?>-trend"></canvas>
            </div>
          <?php else : ?>
            <div class="cdb-ncs-empty">データがありません</div>
          <?php endif; ?>
        </div>
      </div>

      <div class="cdb-ncs-cache-note">最終更新: <?php echo esc_html( $d['generated_at'] ); ?>（24時間キャッシュ）</div>
    </div>

    <script>
    (function(){
      function init(){
        if (typeof Chart === 'undefined') { setTimeout(init, 80); return; }

        var COMMON_TOOLTIP = {
          backgroundColor: 'rgba(15,23,42,0.95)',
          padding: 10, cornerRadius: 6, titleFont: { size: 12 }, bodyFont: { size: 12 }
        };

        <?php if ( $has_pref ) : ?>
        // 都道府県ランキング（横棒）
        new Chart(document.getElementById('<?php echo esc_js( $uid ); ?>-pref'), {
          type: 'bar',
          data: {
            labels: <?php echo $pref_labels; ?>,
            datasets: [{
              label: '新規登録数',
              data: <?php echo $pref_counts; ?>,
              backgroundColor: 'rgba(37, 99, 235, 0.85)',
              borderRadius: 6,
              borderSkipped: false
            }]
          },
          options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
              legend: { display: false },
              tooltip: COMMON_TOOLTIP
            },
            scales: {
              x: { beginAtZero: true, ticks: { precision: 0, color: '#64748b' }, grid: { color: '#f1f5f9' } },
              y: { ticks: { color: '#475569', font: { weight: '600' } }, grid: { display: false } }
            }
          }
        });
        <?php endif; ?>

        <?php if ( $has_kind ) : ?>
        // 法人種別（ドーナツ）
        new Chart(document.getElementById('<?php echo esc_js( $uid ); ?>-kind'), {
          type: 'doughnut',
          data: {
            labels: <?php echo $kind_labels; ?>,
            datasets: [{
              data: <?php echo $kind_counts; ?>,
              backgroundColor: <?php echo $kind_colors; ?>,
              borderWidth: 2,
              borderColor: '#fff'
            }]
          },
          options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '62%',
            plugins: {
              legend: { display: false },
              tooltip: Object.assign({}, COMMON_TOOLTIP, {
                callbacks: {
                  label: function(ctx){
                    var total = ctx.dataset.data.reduce(function(a,b){ return a+b; }, 0);
                    var v = ctx.parsed;
                    var pct = total ? ((v/total)*100).toFixed(1) : 0;
                    return ctx.label + ': ' + v.toLocaleString() + ' 社 (' + pct + '%)';
                  }
                }
              })
            }
          }
        });
        <?php endif; ?>

        <?php if ( $has_trend ) : ?>
        // 日別推移（折れ線）
        var trendCtx = document.getElementById('<?php echo esc_js( $uid ); ?>-trend').getContext('2d');
        var gradient = trendCtx.createLinearGradient(0, 0, 0, 320);
        gradient.addColorStop(0, 'rgba(37, 99, 235, 0.28)');
        gradient.addColorStop(1, 'rgba(37, 99, 235, 0.02)');

        new Chart(trendCtx, {
          type: 'line',
          data: {
            labels: <?php echo $trend_labels; ?>,
            datasets: [{
              label: '新規登録数',
              data: <?php echo $trend_counts; ?>,
              borderColor: '#2563eb',
              backgroundColor: gradient,
              borderWidth: 2,
              tension: 0.3,
              fill: true,
              pointRadius: 2,
              pointHoverRadius: 5,
              pointBackgroundColor: '#2563eb'
            }]
          },
          options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
              legend: { display: false },
              tooltip: COMMON_TOOLTIP
            },
            scales: {
              x: { ticks: { color: '#94a3b8', maxRotation: 0, autoSkip: true, maxTicksLimit: 12 }, grid: { display: false } },
              y: { beginAtZero: true, ticks: { precision: 0, color: '#64748b' }, grid: { color: '#f1f5f9' } }
            }
          }
        });
        <?php endif; ?>
      }
      if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
      } else {
        init();
      }
    })();
    </script>
    <?php
    return ob_get_clean();
  }

  /* ── KPIカードHTML ── */
  private static function kpi_card( string $label, int $value, string $unit, string $sub, string $delta_html, string $cls ): string {
    return '<div class="cdb-ncs-kpi-card ' . esc_attr( $cls ) . '">'
         . '<div class="cdb-ncs-kpi-label">' . esc_html( $label ) . '</div>'
         . '<div class="cdb-ncs-kpi-value">' . number_format( $value ) . '<span class="unit">' . esc_html( $unit ) . '</span></div>'
         . '<div class="cdb-ncs-kpi-sub">' . esc_html( $sub ) . $delta_html . '</div>'
         . '</div>';
  }

  /* ── 前週比デルタ ── */
  private static function delta_html( int $cur, int $prev ): string {
    if ( $prev === 0 && $cur === 0 ) {
      return ' <span class="cdb-ncs-kpi-delta flat">―</span>';
    }
    if ( $prev === 0 ) {
      return ' <span class="cdb-ncs-kpi-delta up">NEW</span>';
    }
    $diff = $cur - $prev;
    $pct  = ( $diff / $prev ) * 100;
    $sign = $diff > 0 ? '+' : '';
    $cls  = $diff > 0 ? 'up' : ( $diff < 0 ? 'down' : 'flat' );
    $arrow = $diff > 0 ? '▲' : ( $diff < 0 ? '▼' : '―' );
    return ' <span class="cdb-ncs-kpi-delta ' . $cls . '">' . $arrow . ' ' . $sign . number_format( $pct, 1 ) . '%</span>';
  }
}

add_action( 'plugins_loaded', [ 'CDB_New_Companies_Stats_Shortcode', 'init' ] );
