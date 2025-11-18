<?php
/**
 * Plugin Name: Live Chat (Shortcode) v2.5
 * Description: Input+Enviar siempre arriba; adjuntos abajo. Optimistic render al enviar. Mantiene adjuntos, auto-remove (1h), CPT auto/JetEngine-friendly, REST URL fix.
 * Version:     0.2.5
 * Author:      Jose Arriaza
 * License:     GPL-2.0-or-later
 * Text Domain: slc
 */
if (!defined('ABSPATH')) exit;

class SLC_Plugin_V25 {
    const CPT='slc_msg'; const NS='slc/v1'; const CRON_HOOK='slc_cleanup_expired_messages'; const EXPIRE_TTL=3600;

    public function __construct(){
        add_action('init', [$this,'ensure_cpt_exists'], 0);
        add_shortcode('live_chat', [$this,'shortcode']);
        add_action('wp_enqueue_scripts', [$this,'assets']);
        add_action('rest_api_init', [$this,'register_rest']);
        add_action('before_delete_post', [$this,'cleanup_on_delete']);
        add_action(self::CRON_HOOK, [$this,'cron_cleanup']);
        add_action('init', [$this,'maybe_schedule_cron']);
    }
    public static function on_activate(){ $i=new self(); $i->ensure_cpt_exists(); $i->maybe_schedule_cron(true); flush_rewrite_rules(false); }
    public static function on_deactivate(){ if($t=wp_next_scheduled(self::CRON_HOOK)) wp_unschedule_event($t,self::CRON_HOOK); flush_rewrite_rules(false); }

    public function ensure_cpt_exists(){ if(post_type_exists(self::CPT)) return; register_post_type(self::CPT,[ 'label'=>'Chat Messages','public'=>false,'show_ui'=>false,'supports'=>['custom-fields'] ]); }
    public function maybe_schedule_cron($force=false){ if($force || !wp_next_scheduled(self::CRON_HOOK)){ add_filter('cron_schedules', function($s){ $s['every_five_minutes']=['interval'=>300,'display'=>__('Every Five Minutes','slc')]; return $s;}); wp_schedule_event(time()+60,'every_five_minutes',self::CRON_HOOK);} }
    public function cron_cleanup(){ global $wpdb; $now=time(); $ids=$wpdb->get_col($wpdb->prepare("SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID=pm.post_id WHERE pm.meta_key='expires_at' AND pm.meta_value<>'' AND pm.meta_value<%d AND p.post_type=%s",$now,self::CPT)); if($ids){ foreach($ids as $id) wp_delete_post((int)$id,true);} }

    public function assets(){
        $css = <<<CSS
.slc-chat-shell{width:100%;max-width:620px;border:1px solid #d9d9d9;border-radius:12px;background:#fff;display:flex;flex-direction:column;font-family:system-ui,-apple-system,Segoe UI,Roboto,Ubuntu,Arial;overflow:hidden}
.slc-topbar{background:#2f3a4a;color:#fff;padding:12px 14px;display:flex;justify-content:space-between;align-items:center;font-weight:700}
.slc-users{background:rgba(255,255,255,.14);padding:4px 10px;border-radius:999px;font-size:12px}
.slc-messages{background:#f2f5f7;min-height:240px;max-height:420px;overflow-y:auto;padding:16px;display:flex;flex-direction:column;gap:12px}
.slc-msg{display:flex;gap:10px;align-items:flex-start;position:relative;padding-right:48px}
.slc-avatar{width:38px;height:38px;border-radius:50%;background:#9aa4af;display:flex;align-items:center;justify-content:center;font-weight:700;color:#fff;flex:none}
.slc-bubble{background:#fff;border:1px solid rgba(0,0,0,.06);border-radius:10px;padding:8px 10px;min-width:140px;max-width:80%;box-shadow:0 2px 6px rgba(0,0,0,.03)}
.slc-meta{font-size:11px;color:#7a838e;margin-bottom:2px;display:flex;gap:6px;align-items:center}
.slc-text{font-size:14px;line-height:1.45}
.slc-attach{margin-top:6px}
.slc-attach a{color:#2f3a4a;font-weight:600;text-decoration:underline;font-size:13px;word-break:break-all}
.slc-attach img{max-width:180px;border-radius:6px;display:block}
.slc-attach video{max-width:220px;border-radius:6px;display:block}
/* Join */
.slc-joinbox{background:#fff;padding:12px;border-top:1px solid #e3e7eb;display:grid;gap:10px}
.slc-joinbox input[type=text],.slc-joinbox select{width:100%;border:1px solid #d2d6db;border-radius:8px;padding:10px;background:#fff}
.slc-terms{display:flex;gap:8px;align-items:center;font-size:12px;flex-wrap:wrap}
.slc-joinbox .slc-join-btn{width:100%;background:#2f3a4a;color:#fff;border:none;border-radius:8px;padding:10px;font-weight:700;cursor:pointer}
/* Composer split in two rows */
.slc-composer{border-top:1px solid #dcdfe3;background:#fff}
.slc-composer-top{display:grid;grid-template-columns:1fr auto;gap:8px;align-items:center;padding:8px}
.slc-input{border:1px solid #d2d6db;border-radius:999px;padding:10px 14px;background:#fff;width:100%;font-size:14px}
.slc-send{width:42px;height:42px;border-radius:50%;border:none;background:#2f3a4a;cursor:pointer;display:flex;align-items:center;justify-content:center}
.slc-send svg{width:18px;height:18px;fill:#fff}
.slc-composer-bottom{display:flex;gap:8px;padding:6px 8px;border-top:1px solid #eef1f4}
.slc-btn{width:38px;height:38px;border:1px solid #d2d6db;background:#f7f8fa;border-radius:8px;cursor:pointer;display:flex;align-items:center;justify-content:center}
.slc-btn svg{width:18px;height:18px;fill:#2f3a4a}
@media(max-width:480px){ .slc-messages{max-height:360px} }
CSS;
        wp_register_style('slc-inline', false);
        wp_enqueue_style('slc-inline');
        wp_add_inline_style('slc-inline', $css);
        // Append additional styles for join overlay, avatar panel and moderation controls.
        $extra_css = <<<CSS
/* Overlay that prompts the user to join the chat */
.slc-join-overlay{
    position:absolute;
    top:0;
    left:0;
    right:0;
    bottom:0;
    background:#d6ff92; /* bright pastel green to match Figma */
    z-index:100;
    display:flex;
    flex-direction:column;
    align-items:center;
    justify-content:flex-start;
    padding:30px 20px;
    gap:16px;
    overflow-y:auto;
    text-align:left;
}
.slc-join-overlay h3{
    margin:0;
    font-size:24px;
    line-height:1.2;
    color:#000;
    font-weight:700;
    text-align:left;
}
.slc-join-overlay .slc-join-subtext{
    font-size:14px;
    color:#333;
    margin-top:-4px;
    margin-bottom:8px;
}
.slc-join-overlay label{
    width:100%;
    font-size:13px;
    color:#000;
}
.slc-join-overlay input[type=text]{
    width:100%;
    border:1px solid #a1c664;
    border-radius:8px;
    padding:10px;
    font-size:14px;
    margin-top:6px;
    background:#fff;
}
.slc-join-overlay .slc-rules-toggle{
    display:inline-flex;
    align-items:center;
    gap:4px;
    font-size:13px;
    color:#0073aa;
    cursor:pointer;
    text-decoration:underline;
    margin-top:6px;
}
.slc-join-overlay .slc-rules-popup{
    display:none;
    background:#fff;
    border:1px solid #d9d9d9;
    border-radius:8px;
    padding:10px;
    font-size:12px;
    color:#2f3a4a;
    box-shadow:0 4px 8px rgba(0,0,0,0.1);
    width:100%;
    max-width:360px;
    line-height:1.4;
}
.slc-join-overlay .slc-rules-popup ul{
    padding-left:20px;
    margin:0;
}
.slc-join-overlay .slc-rules-popup li{
    margin-bottom:6px;
}
.slc-join-overlay .slc-terms{
    display:flex;
    align-items:center;
    gap:6px;
    font-size:13px;
    color:#000;
}
.slc-join-overlay .slc-enter-btn{
    width:100%;
    background:#2f3a4a;
    color:#fff;
    border:none;
    border-radius:8px;
    padding:12px;
    font-weight:700;
    cursor:pointer;
    font-size:15px;
    margin-top:10px;
}
/* User info row inside chat after joining */
.slc-user-info{
    display:flex;
    justify-content:space-between;
    align-items:center;
    padding:8px 12px;
    border-top:1px solid #e3e7eb;
    background:#f7fcf3;
    font-size:14px;
    font-weight:600;
    color:#000;
}
.slc-user-info .slc-user-greeting{
    flex:1;
}
.slc-user-info .slc-avatar-btn{
    position:relative;
    width:48px;
    height:48px;
    border-radius:50%;
    display:flex;
    align-items:center;
    justify-content:center;
    cursor:pointer;
    font-size:26px;
    color:#fff;
}
.slc-user-info .slc-avatar-btn::after{
    content:'';
    position:absolute;
    bottom:4px;
    right:4px;
    width:10px;
    height:10px;
    background:#5cd85c;
    border-radius:50%;
    border:2px solid #fff;
}
/* Vertical avatar panel (ghost colour palette) */
/*.slc-avatar-panel{
    position:absolute;
    top:50%;
    right:-60px;
    transform:translateY(-50%);
    background:#fff;
    border:1px solid #dcdfe3;
    border-radius:8px;
    padding:6px;
    display:none;
    flex-direction:column;
    gap:4px;
    box-shadow:0 2px 8px rgba(0,0,0,0.1);
    z-index:200;
}
.slc-avatar-panel .slc-avatar-option{
    width:40px;
    height:40px;
    border-radius:50%;
    display:flex;
    align-items:center;
    justify-content:center;
    font-size:22px;
    color:#fff;
    cursor:pointer;
    border:2px solid transparent;
}
.slc-avatar-panel .slc-avatar-option.active{
    border-color:#2f3a4a;
}*/
/* Moderation controls inside each message */
.slc-actions{
    position:absolute;
    right:8px;
    top:8px;
    display:flex;
    flex-direction:column;
    gap:4px;
}
.slc-ban-btn,
.slc-del-btn{
    width:24px;
    height:24px;
    border:none;
    border-radius:50%;
    cursor:pointer;
    color:#fff;
    font-size:14px;
    display:flex;
    align-items:center;
    justify-content:center;
}
.slc-ban-btn{ background:#f39c12; }
.slc-del-btn{ background:#e74c3c; }
/* Deleted message styling */
.slc-msg.slc-deleted .slc-bubble{
    background:#ffecec;
    border-color:#f5c6c6;
}
.slc-msg.slc-deleted .slc-text{
    color:#e74c3c;
}
/* Ban overlay shown when a user is suspended */
.slc-ban-overlay{
    position:absolute;
    top:0;
    left:0;
    right:0;
    bottom:0;
    background:rgba(255,0,0,0.1);
    z-index:150;
    display:flex;
    align-items:center;
    justify-content:center;
}
.slc-ban-overlay .slc-ban-message{
    background:#e74c3c;
    color:#fff;
    padding:20px;
    border-radius:12px;
    max-width:80%;
    text-align:center;
    font-size:14px;
}
/* -------------------------------------------------------------------
   Additional overrides to approximate the provided Figma design.
   These rules override earlier declarations and focus on colours,
   borders and layout tweaks to match the aesthetic shown in the
   screenshots supplied by the user.  Colours and fonts are chosen
   heuristically to approximate the green/black palette.               */

/* Container: white background with bold border and rounded corners */
.slc-chat-shell{
    border:2px solid #000;
    border-radius:20px;
    background:#fff;
    overflow:hidden;
}
/* Top bar: white with bottom border; online counter in green pill */
/* Top bar tipo Figma */
.slc-topbar{
    position:relative;
    background:#fff;
    color:#000;
    border-bottom:1px solid #ddd;
    padding:18px 14px 10px; /* un poco más de padding arriba para la pastilla */
    font-family:inherit;
}

/* Título Live chat alineado a la izquierda */
.slc-title{
    font-size:16px;
    font-weight:700;
}

/* Pastilla de “usuarios online” centrada arriba */
.slc-users{
    position:absolute;
    top:0;
    left:50%;
    transform:translate(-50%, -50%);
    background:#caff57;
    border-radius:999px;
    padding:4px 12px;
    display:inline-flex;
    align-items:center;
    gap:6px;
    font-size:12px;
    font-weight:600;
    color:#000;
    box-shadow:0 2px 4px rgba(0,0,0,0.15);
}

/* Icono de usuario dentro de la pastilla */
.slc-users-icon svg{
    width:14px;
    height:14px;
    stroke:#000;
    fill:none;
    stroke-width:1.7;
}

/* Número (ej. 6.6K) */
.slc-count{
    display:inline-block;
}

.slc-users{
    background:#caff57;
    color:#000;
    border-radius:20px;
    font-size:12px;
    padding:2px 8px;
    font-weight:600;
}
/* Messages area: light background and no bubble boxes; names inherit colour */
.slc-messages{
    background:#f7f8f8; /* CAMBIO: Fondo gris claro, similar a Figma */
    padding:16px;
    display:flex;
    flex-direction:column;
    gap:12px;
    max-height:360px;
    overflow-y:auto;
}
.slc-msg{
    display:flex;
    align-items:flex-start;
    gap:10px;
}
.slc-avatar{
    width:32px;
    height:32px;
    border-radius:50%;
    font-size:20px;
    /* CAMBIO: Fondo blanco para el círculo del avatar */
    background:#fff;
    border:1px solid #d9d9d9; /* Se agrega un borde ligero para que resalte en el fondo gris */
    display:flex;
    align-items:center;
    justify-content:center;
    color:#fff;
    flex:none;
}
.slc-avatar img{
    width:100%;
    height:100%;
    object-fit:contain;
    padding:4px; /* Pequeño padding para que el icono no toque el borde blanco */
}
.slc-bubble{
    border:none;
    background:transparent;
    padding:0;
    box-shadow:none;
    max-width:100%;
}
.slc-meta{
    display:block;
    margin:0;
    padding:0;
    font-size:14px;
    line-height:1.3;
}
.slc-meta strong{
    font-weight:700;
    margin-right:4px;
}
.slc-text{
    font-size:14px;
    margin-top:2px;
    line-height:1.4;
}
/* Composer: simple rounded input with green send button and ghost icon */
.slc-composer{
    border-top:1px solid #ddd;
    background:#fff;
}
.slc-composer-top{
    display:flex;
    align-items:center;
    gap:6px;
    padding:10px;
}
.slc-input{
    border:1px solid #ccc;
    border-radius:999px;
    padding:10px 14px;
    width:100%;
    background:#fff;
    font-size:14px;
}
.slc-send{
    width:40px;
    height:40px;
    border-radius:50%;
    background:#caff57;
    border:none;
    cursor:pointer;
    display:flex;
    align-items:center;
    justify-content:center;
}
.slc-send svg{
    width:18px;
    height:18px;
    fill:#000;
}
.slc-composer-bottom{
    display:none; /* hide attachment buttons in Figma look */
}
/* User greeting row overrides for Figma style */
.slc-user-info{
    background:transparent;
    border-top:1px solid #ddd;
    padding:10px 14px;
    font-size:16px;
    font-weight:700;
    color:#000;
}
.slc-user-info .slc-user-greeting{
    font-weight:700;
    font-size:18px;
}
.slc-user-info .slc-avatar-btn{
    width:60px;
    height:60px;
    font-size:32px;
    border-radius:50%;
    position:relative;
    display:flex;
    align-items:center;
    justify-content:center;
    cursor:pointer;
}
.slc-user-info .slc-avatar-btn img{
    width:100%;
    height:100%;
    object-fit:contain;
    padding:8px; /* Pequeño padding para la imagen de previsualización */
}
.slc-user-info .slc-avatar-btn::after{
    content:'+';
    position:absolute;
    bottom:4px;
    right:-6px;
    width:20px;
    height:20px;
    background:#caff57;
    color:#000;
    border-radius:50%;
    font-size:16px;
    line-height:20px;
    text-align:center;
    font-weight:700;
}
/* Normas modal overlay and box */
.slc-normas-overlay{
    position:fixed;
    top:0;
    left:0;
    right:0;
    bottom:0;
    background:rgba(0,0,0,0.4);
    z-index:300;
    display:flex;
    align-items:center;
    justify-content:center;
}
.slc-normas-box{
    background:#fff;
    border:2px solid #000;
    border-radius:16px;
    padding:20px;
    width:90%;
    max-width:420px;
    font-family:inherit;
}
.slc-normas-box h4{
    margin-top:0;
    margin-bottom:12px;
    font-size:20px;
    font-weight:700;
    display:flex;
    justify-content:space-between;
    align-items:center;
}
.slc-normas-box h4 button{
    background:none;
    border:none;
    font-size:22px;
    line-height:1;
    cursor:pointer;
}
.slc-normas-box .slc-normas-list{
    list-style:none;
    padding-left:0;
    margin:0;
}
.slc-normas-box .slc-normas-item{
    display:flex;
    align-items:flex-start;
    gap:10px;
    margin-bottom:12px;
    font-size:14px;
}
.slc-normas-box .slc-normas-number{
    width:24px;
    height:24px;
    border-radius:50%;
    background:#caff57;
    color:#000;
    font-weight:700;
    display:flex;
    align-items:center;
    justify-content:center;
    flex:none;
}
.slc-normas-box .slc-normas-text{
    flex:1;
    color:#000;
    line-height:1.4;
}
/* Confirm modals for admin actions */
.slc-confirm-overlay{
    position:fixed;
    top:0;
    left:0;
    right:0;
    bottom:0;
    background:rgba(0,0,0,0.4);
    z-index:400;
    display:flex;
    align-items:center;
    justify-content:center;
}
.slc-confirm-box{
    padding:24px;
    border-radius:16px;
    color:#000;
    font-size:16px;
    font-weight:600;
    max-width:380px;
    text-align:center;
    border:2px solid #000;
}
.slc-confirm-red{
    background:#ffd1d1;
}
.slc-confirm-yellow{
    background:#fff4c2;
}
.slc-confirm-buttons{
    display:flex;
    justify-content:center;
    gap:20px;
    margin-top:20px;
}
.slc-confirm-buttons button{
    width:64px;
    height:40px;
    border-radius:8px;
    border:2px solid #000;
    font-size:16px;
    font-weight:700;
    cursor:pointer;
}
.slc-confirm-yes{
    background:#caff57;
}
.slc-confirm-no{
    background:#f4f4f4;
}
/* Hide the legacy joinbox since the new join overlay handles user entry */
.slc-joinbox{
    display:none !important;
}
/* Overlay centrado */
.slc-avatar-overlay{
    position:fixed;
    inset:0;
    background:rgba(0,0,0,0.25);
    z-index:500;
    display:flex;
    align-items:center;
    justify-content:center;
}

/* Caja tipo "móvil" */
.slc-avatar-overlay-inner{
    background:#fff;
    border:2px solid #000;
    border-radius:24px;
    padding:16px 12px 10px;
    max-width:360px;
    width:90%;
    max-height:520px;
    box-shadow:0 4px 12px rgba(0,0,0,0.18);
    display:flex;
    flex-direction:column;
    align-items:center;
    overflow-y:auto;
}

/* Grilla de avatares */
.slc-avatar-grid{
    display:grid;
    grid-template-columns:repeat(6, 1fr);
    gap:6px;
    width:100%;
}

/* Botón de avatar: círculo de color */
.slc-avatar-option{
    width:40px;
    height:40px;
    border-radius:50%;
    border:2px solid transparent;
    display:flex;
    align-items:center;
    justify-content:center;
    cursor:pointer;
    overflow:hidden;
}

.slc-avatar-option img{
    width:70%;
    height:70%;
    object-fit:contain;
    display:block;
    pointer-events:none; /* para evitar que el img bloquee clics */
}

/* Seleccionado: borde negro */
.slc-avatar-option.slc-avatar-active{
    border-color:#000;
}

/* Botón de cerrar */
.slc-avatar-closebtn{
    margin-top:10px;
    width:32px;
    height:32px;
    border-radius:50%;
    border:2px solid #000;
    background:#caff57;
    display:flex;
    align-items:center;
    justify-content:center;
    font-size:18px;
    font-weight:700;
    cursor:pointer;
}

CSS;
        wp_add_inline_style('slc-inline', $extra_css);

        wp_enqueue_script('wp-api-fetch');
        wp_add_inline_script('wp-api-fetch', 'wp.apiFetch.use( wp.apiFetch.createNonceMiddleware("'.wp_create_nonce('wp_rest').'") );');

        wp_register_script('slc-js-v25', '', [], '0.2.5', true);
        wp_enqueue_script('slc-js-v25');
        
        // Modificación: Definición de la paleta con IDs de figura y colores exactos
        // Asumimos que hay 23 iconos por carpeta de color (como se ve en la imagen).
        $figure_ids = [];
        for ($i = 1; $i <= 23; $i++) {
            $figure_ids[] = 'icono'.$i;
        }

        $avatars = [
            // Los IDs deben coincidir con los nombres de tus carpetas (sin tilde): iconos_rojos, etc.
            ['id' => 'rojos',    'color' => '#FF7D7D', 'figures' => $figure_ids], 
            ['id' => 'verdes',   'color' => '#A4FEA7', 'figures' => $figure_ids],
            ['id' => 'rosados',  'color' => '#F8BBFF', 'figures' => $figure_ids],
            ['id' => 'celestes', 'color' => '#83DDF8', 'figures' => $figure_ids],
            ['id' => 'naranjas', 'color' => '#FD8D5D', 'figures' => $figure_ids],
            ['id' => 'morados',  'color' => '#C8A4FE', 'figures' => $figure_ids],
        ];

        // URL base para los avatares: [base]/iconos_[color_id]/[figure_id].png
        $avatar_base_url = plugins_url('assets/', __FILE__);

        wp_localize_script('slc-js-v25', 'SLC', [
            'root'     => esc_url_raw( rest_url(self::NS) ),
            'nonce'    => wp_create_nonce('wp_rest'),
            'maxImage' => 2*1024*1024,
            'maxFile'  => 5*1024*1024,
            'maxVideo' => 10*1024*1024,
            'is_admin' => current_user_can('manage_options'),
            'avatars'  => $avatars,
            'avatar_base_url' => $avatar_base_url, // NUEVO: URL base para JS
        ]);
    }

    public function shortcode($atts=[]){
        $a = shortcode_atts([ 'room'=>'', 'max'=>100, 'require_join'=>'0' ], $atts, 'live_chat');
        $room = $a['room'] ?: 'slc_global';
        $require_join = $a['require_join'] === '1';

        $rules_text   = get_post_meta(get_the_ID(), 'slc_rules_text', true);
        $terms_url    = get_post_meta(get_the_ID(), 'slc_terms_url', true);
        $require_terms= (bool)get_post_meta(get_the_ID(), 'slc_require_terms', true);
        $require_nick = (bool)get_post_meta(get_the_ID(), 'slc_require_nick', true);
        $normas_label = $rules_text ? 'Normas del Chat' : 'Normas';

        ob_start(); ?>
        <div class="slc-chat-shell" data-room="<?php echo esc_attr($room); ?>" data-max="<?php echo intval($a['max']); ?>" data-require-join="<?php echo $require_join?'1':'0'; ?>">
            <div class="slc-topbar">
                <div class="slc-title">Live chat</div>
                <div class="slc-users">
                    <span class="slc-users-icon">
                        <!-- icono usuario simple -->
                        <svg viewBox="0 0 24 24" aria-hidden="true">
                            <circle cx="12" cy="8" r="3"></circle>
                            <path d="M5 19c0-3 2.5-5 7-5s7 2 7 5"></path>
                        </svg>
                    </span>
                    <span class="slc-count">0</span>
                </div>
            </div>
            <div class="slc-messages" aria-live="polite"></div>

            <div class="slc-composer">
                <div class="slc-composer-top">
                    <input type="text" class="slc-input" placeholder="Enter message here" maxlength="300">
                    <button class="slc-send" type="button" aria-label="Enviar">
                        <svg viewBox='0 0 24 24'><path d='M2 21l21-9L2 3v7l15 2-15 2z'/></svg>
                    </button>
                </div>
                <div class="slc-composer-bottom">
                    <button type="button" class="slc-btn slc-choose-image" title="Imagen" aria-label="Insertar imagen">
                        <svg viewBox='0 0 24 24'><path d='M21 19V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2zM8.5 8A1.5 1.5 0 1 1 7 9.5 1.5 1.5 0 0 1 8.5 8zm-3.5 9l4.5-6 3.5 4.5L16 13l4 4z'/></svg>
                    </button>
                    <button type="button" class="slc-btn slc-choose-file" title="Archivo" aria-label="Adjuntar archivo">
                        <svg viewBox='0 0 24 24'><path d='M16.5 6.5l-8 8a3 3 0 0 0 4.24 4.24l7.07-7.07A5 5 0 0 0 8 7.07L3.64 11.4'/></svg>
                    </button>
                    <button type="button" class="slc-btn slc-choose-video" title="Video" aria-label="Adjuntar video">
                        <svg viewBox='0 0 24 24'><path d='M17 10.5V6a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-4.5l4 4v-11z'/></svg>
                    </button>
                    <input type="file" class="slc-hidden-input slc-input-image" accept="image/*">
                    <input type="file" class="slc-hidden-input slc-input-file">
                    <input type="file" class="slc-hidden-input slc-input-video" accept="video/*">
                </div>
            </div>

            <div class="slc-joinbox" <?php echo $require_join?'':'style="display:none"'; ?>>
                <input type="text" class="slc-nick" placeholder="Nombre o Nickname (máx. 20)" maxlength="20" <?php echo $require_nick?'required':''; ?> />
                <select class="slc-rules">
                    <option value=""><?php echo esc_html($normas_label); ?></option>
                    <option value="no-spam">No spam ni publicidad</option>
                    <option value="respeto">Respeto entre usuarios</option>
                    <option value="contenido">Contenido apropiado</option>
                </select>
                <label class="slc-terms">
                    <input type="checkbox" class="slc-accept" <?php echo $require_terms?'required':''; ?> /> Acepto las normas
                    <?php if ($terms_url): ?><a href="<?php echo esc_url($terms_url); ?>" target="_blank" rel="noopener">ver</a><?php endif; ?>
                </label>
                <?php if ($rules_text): ?><div class="slc-rules-text"><?php echo wp_kses_post($rules_text); ?></div><?php endif; ?>
                <button type="button" class="slc-join-btn">Entrar al chat</button>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    public function register_rest(){
        register_rest_route(self::NS, '/messages', [[ 'methods'=>'GET','permission_callback'=>'__return_true','callback'=>[$this,'rest_list_messages'] ]]);
        register_rest_route(self::NS, '/message', [[ 'methods'=>'POST','permission_callback'=>'__return_true','callback'=>[$this,'rest_post_message'] ]]);
        register_rest_route(self::NS, '/presence', [[ 'methods'=>'POST','permission_callback'=>'__return_true','callback'=>[$this,'rest_presence'] ]]);
        register_rest_route(self::NS, '/upload', [[ 'methods'=>'POST','permission_callback'=>'__return_true','callback'=>[$this,'rest_upload_file'] ]]);
        // Additional endpoints for moderation and status
        register_rest_route(self::NS, '/delete', [[ 'methods'=>'POST','permission_callback'=>[$this,'rest_can_manage'],'callback'=>[$this,'rest_delete_message'] ]]);
        register_rest_route(self::NS, '/ban',    [[ 'methods'=>'POST','permission_callback'=>[$this,'rest_can_manage'],'callback'=>[$this,'rest_ban_user'] ]]);
        register_rest_route(self::NS, '/status', [[ 'methods'=>'GET','permission_callback'=>'__return_true','callback'=>[$this,'rest_status'] ]]);
    }

    /**
     * Permission callback to restrict certain endpoints to administrators.
     *
     * @return bool
     */
    public function rest_can_manage(){
        return current_user_can('manage_options');
    }

    public function rest_upload_file(WP_REST_Request $req){
        if (empty($_FILES['file'])) return new WP_Error('no_file','No file sent',['status'=>400]);
        $file=$_FILES['file']; $type=$req->get_param('type');
        $max=['image'=>2*1024*1024,'file'=>5*1024*1024,'video'=>10*1024*1024]; $limit=$max[$type]??(5*1024*1024);
        if ($file['size']>$limit) return new WP_Error('too_big','File too large',['status'=>400]);
        require_once ABSPATH.'wp-admin/includes/file.php'; $m=wp_handle_upload($file,['test_form'=>false]); if(isset($m['error'])) return new WP_Error('upload_error',$m['error'],['status'=>400]);
        return rest_ensure_response(['url'=>$m['url'],'type'=>$type,'name'=>basename($m['file'])]);
    }

    public function rest_list_messages(WP_REST_Request $req){
        $room=sanitize_text_field($req->get_param('room'));
        $limit=min(200,max(1,intval($req->get_param('limit')??50)));
        $q=new WP_Query([
            'post_type'      => self::CPT,
            'posts_per_page' => $limit,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'meta_query'     => [[ 'key'=>'room','value'=>$room ]],
        ]);
        $items=[];
        foreach($q->posts as $p){
            $att=get_post_meta($p->ID,'attachment',true);
            $items[]=[
                'id'        => $p->ID,
                'nick'      => get_post_meta($p->ID,'nick',true),
                'text'      => get_post_meta($p->ID,'text',true),
                'color'     => get_post_meta($p->ID,'color',true),
                'avatar'    => get_post_meta($p->ID,'avatar',true),
                'figure_id' => get_post_meta($p->ID,'figure_id',true), // MODIFICADO: Cargar figure_id
                'deleted'   => (bool)get_post_meta($p->ID,'deleted',true),
                'ts'        => get_post_time('U',true,$p),
                'attachment'=> $att?json_decode($att,true):null,
            ];
        }
        return rest_ensure_response(array_reverse($items));
    }

    public function rest_post_message(WP_REST_Request $req){
        $nonce = $req->get_header('X-WP-Nonce') ?: $req->get_param('nonce');
        if (is_user_logged_in()) {
            if (!wp_verify_nonce($nonce, 'wp_rest')) {
                return new WP_Error('invalid_nonce','Invalid nonce',['status'=>403]);
            }
        }
        $room  = sanitize_text_field($req->get_param('room'));
        $nick  = sanitize_text_field($req->get_param('nick'));
        $avatar= sanitize_text_field($req->get_param('avatar'));
        $figure= sanitize_text_field($req->get_param('figure_id')); // MODIFICADO: Obtener figure_id
        $text  = trim(wp_strip_all_tags($req->get_param('text')));
        $attachment = $req->get_param('attachment');
        $iphash = wp_hash($_SERVER['REMOTE_ADDR']??'x');
        // Banned users cannot post messages
        $banned = get_option('slc_banned_ips',[]);
        if(isset($banned[$iphash]) && $banned[$iphash] > time()){
            return new WP_Error('banned','User banned',['status'=>403,'banned_until'=>$banned[$iphash]]);
        }
        if(strlen($nick) < 2 || strlen($nick) > 20){
            return new WP_Error('bad_nick','Nickname inválido',['status'=>400]);
        }
        if($text === '' && empty($attachment)){
            return new WP_Error('bad_text','Mensaje vacío',['status'=>400]);
        }
        if($text !== '' && mb_strlen($text) > 300){
            return new WP_Error('bad_text','Mensaje demasiado largo',['status'=>400]);
        }
        foreach(['http://','https://','sexo','apuestas'] as $b){
            if(stripos($text,$b) !== false) return new WP_Error('spam','Contenido no permitido',['status'=>400]);
        }
        $color = sanitize_hex_color($req->get_param('color')) ?: '#' . substr(md5($nick),0,6);
        $id    = wp_insert_post(['post_type'=>self::CPT,'post_status'=>'publish','post_title'=>'msg']);
        if(is_wp_error($id)) return $id;
        // Persist meta
        update_post_meta($id,'room',$room);
        update_post_meta($id,'nick',$nick);
        update_post_meta($id,'text',$text);
        update_post_meta($id,'color',$color);
        update_post_meta($id,'avatar',$avatar);
        update_post_meta($id,'figure_id',$figure); // MODIFICADO: Guardar figure_id
        update_post_meta($id,'iphash',$iphash);
        update_post_meta($id,'expires_at', time()+self::EXPIRE_TTL);
        if($attachment){
            update_post_meta($id,'attachment', wp_json_encode($attachment));
        }
        return rest_ensure_response([
            'id'        => $id,
            'nick'      => $nick,
            'text'      => $text,
            'color'     => $color,
            'avatar'    => $avatar,
            'figure_id' => $figure, // MODIFICADO: Devolver figure_id
            'ts'        => time(),
            'attachment'=> $attachment,
        ]);
    }

    public function rest_presence(WP_REST_Request $req){
        $room = sanitize_text_field($req->get_param('room')) ?: '';
        // Identify the visitor by hashed IP.  We use the IP address as a proxy
        // for a user session and store it alongside an expiry timestamp.
        $iphash = wp_hash($_SERVER['REMOTE_ADDR'] ?? 'x');
        $now    = time();
        // Retrieve the current presence map for this room from a transient.
        $key    = 'slc_presence_' . md5($room);
        $data   = get_transient($key);
        if(!is_array($data)) $data = [];
        // Remove expired entries
        foreach($data as $hash => $expires){
            if($expires < $now) unset($data[$hash]);
        }
        // Mark this IP as present for the next 30 seconds
        $data[$iphash] = $now + 30;
        // Store back with a TTL slightly longer than the expiry window
        set_transient($key, $data, 60);
        return rest_ensure_response(['online'=>count($data)]);
    }

    public function cleanup_on_delete($post_id){
        $room='room_'.$post_id; $q=new WP_Query([ 'post_type'=>self::CPT,'posts_per_page'=>-1,'meta_key'=>'room','meta_value'=>$room,'fields'=>'ids' ]);
        foreach($q->posts as $id) wp_delete_post($id,true);
    }

    /**
     * Deletes a message by marking it as deleted. Only administrators can call this.
     */
    public function rest_delete_message(WP_REST_Request $req){
        $msg_id = intval($req->get_param('id'));
        if(!$msg_id){
            return new WP_Error('no_id','Missing id',['status'=>400]);
        }
        if(get_post_type($msg_id) !== self::CPT){
            return new WP_Error('bad_id','Invalid message',['status'=>404]);
        }
        update_post_meta($msg_id,'deleted',1);
        return rest_ensure_response(['deleted'=>true]);
    }

    /**
     * Bans a user for 30 days based on the IP hash stored on a message.  The message is also marked as deleted.
     */
    public function rest_ban_user(WP_REST_Request $req){
        $msg_id = intval($req->get_param('id'));
        if(!$msg_id){
            return new WP_Error('no_id','Missing id',['status'=>400]);
        }
        if(get_post_type($msg_id) !== self::CPT){
            return new WP_Error('bad_id','Invalid message',['status'=>404]);
        }
        $iphash = get_post_meta($msg_id,'iphash',true);
        if(!$iphash){
            return new WP_Error('no_ip','IP hash missing',['status'=>400]);
        }
        $banned = get_option('slc_banned_ips',[]);
        $until  = time() + (30*24*60*60);
        $banned[$iphash] = $until;
        update_option('slc_banned_ips',$banned);
        update_post_meta($msg_id,'deleted',1);
        return rest_ensure_response(['banned_until'=>$until]);
    }

    /**
     * Returns the ban expiry timestamp for the current visitor.  If not banned, 0 is returned.
     * Expired bans are cleaned up.
     */
    public function rest_status(WP_REST_Request $req){
        $iphash = wp_hash($_SERVER['REMOTE_ADDR']??'x');
        $banned = get_option('slc_banned_ips',[]);
        $until  = isset($banned[$iphash]) ? $banned[$iphash] : 0;
        if($until && $until < time()){
            unset($banned[$iphash]);
            update_option('slc_banned_ips',$banned);
            $until = 0;
        }
        return rest_ensure_response(['banned_until'=>$until]);
    }
}
register_activation_hook(__FILE__, ['SLC_Plugin_V25','on_activate']);
register_deactivation_hook(__FILE__, ['SLC_Plugin_V25','on_deactivate']);
new SLC_Plugin_V25();

add_action('wp_print_footer_scripts', function () {
?>
<script id="slc-js-inline-v25-new">
(function(){
  // MODIFICADO: Se elimina el fantasma y se añade la función para generar la URL del icono
  // Build URL for the avatar image based on the color ID and figure ID
  function getAvatarUrl(color_id, figure_id){
    // URL: [base]/iconos_[color_id]/icono[figure_id].png
    // Ejemplo: /wp-content/plugins/slc/assets/iconos_rojos/icono1.png
    return SLC.avatar_base_url + 'iconos_' + color_id + '/' + figure_id + '.png';
  }

  // Escape HTML to prevent XSS when rendering untrusted strings
  function escapeHtml(s){
    return (s || '').replace(/[&<>"']/g, function(m){
      return { '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#039;' }[m];
    });
  }
  // Build HTML for attachments (image/video/file)
  function renderAttachment(a){
    if(!a || !a.url) return '';
    if(a.type === 'image') return '<div class="slc-attach"><img src="'+a.url+'" alt="'+escapeHtml(a.name||'image')+'"></div>';
    if(a.type === 'video') return '<div class="slc-attach"><video src="'+a.url+'" controls></video></div>';
    return '<div class="slc-attach"><a href="'+a.url+'" target="_blank" rel="noopener">'+escapeHtml(a.name||'archivo')+'</a></div>';
  }
  // Build markup for a single chat message
  function bubbleHTML(m){
    const t    = m.ts ? new Date(m.ts*1000).toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'}) : '';
    const bg   = m.color || '#9aa4af';
    // MODIFICADO: Renderizar la imagen del avatar en lugar del emoji
    const avatar_img_url = getAvatarUrl(m.avatar, m.figure_id || 'icono1');
    const avatar = '<div class="slc-avatar" style="background:'+bg+'"><img src="'+avatar_img_url+'" alt="Avatar"></div>';
    // Colour the nickname to match the avatar colour
    const meta   = '<div class="slc-meta"><strong style="color:'+bg+'">'+escapeHtml(m.nick)+'</strong><span>'+t+'</span></div>';
    const text   = m.deleted ? '<div class="slc-text slc-deleted-msg">Este mensaje fue eliminado por el equipo de moderación.</div>' : (m.text ? '<div class="slc-text">'+escapeHtml(m.text)+'</div>' : '');
    const att    = m.deleted ? '' : renderAttachment(m.attachment);
    const delCls = m.deleted ? ' slc-deleted' : '';
    let actions  = '';
    if(SLC.is_admin && !m.deleted){
      actions = '<div class="slc-actions" data-id="'+m.id+'">'
              +'<button type="button" class="slc-del-btn" title="Borrar">🗑️</button>'
              +'<button type="button" class="slc-ban-btn" title="Expulsar">🚫</button>'
              +'</div>';
    }
    return '<div class="slc-msg'+delCls+'" data-msg-id="'+m.id+'">'+avatar+'<div class="slc-bubble">'+meta+text+att+'</div>'+actions+'</div>';
  }
  // Display the modal with chat rules.  This overlay shows the
  // enumerated list of rules defined below.  It can be dismissed
  // by clicking the close button.  Only one instance exists at a
  // time.
  function showNormasModal(){
    // Remove existing normas overlay if any
    const existing = document.querySelector('.slc-normas-overlay');
    if(existing) existing.remove();
    // Define the rules as an array of strings for flexibility
    const reglas = [
      'Respeto ante todo. No se permiten insultos, amenazas ni lenguaje discriminatorio hacia otros usuarios, figuras públicas o grupos.',
      'Sin spam ni autopromoción. Evita publicar enlaces externos o contenido repetitivo.',
      'Moderación activa. Los moderadores pueden eliminar mensajes o expulsar usuarios que incumplan las normas sin previo aviso.',
      'Opinión libre, pero responsable. Puedes debatir con intensidad, pero nunca con agresión.',
      'Privacidad garantizada. No se solicitarán correos electrónicos ni datos personales. Solo necesitas un nombre o apodo.',
      'Al participar, aceptas estas normas y reconoces que tus mensajes pueden ser visibles públicamente en la sección de chat en vivo.'
    ];
    const overlay = document.createElement('div');
    overlay.className = 'slc-normas-overlay';
    const box = document.createElement('div');
    box.className = 'slc-normas-box';
    let inner = '<h4>Normas del Chat<button type="button" class="slc-normas-close">✕</button></h4>';
    inner += '<ul class="slc-normas-list">';
    reglas.forEach(function(txt,idx){
      inner += '<li class="slc-normas-item"><span class="slc-normas-number">'+(idx+1)+'</span><span class="slc-normas-text">'+escapeHtml(txt)+'</span></li>';
    });
    inner += '</ul>';
    box.innerHTML = inner;
    overlay.appendChild(box);
    document.body.appendChild(overlay);
    box.querySelector('.slc-normas-close').addEventListener('click', function(){ overlay.remove(); });
    // Clicking outside the box also closes the modal
    overlay.addEventListener('click', function(ev){ if(ev.target === overlay) overlay.remove(); });
  }
  // Show a confirmation modal for admin actions.  type can be 'delete' or 'ban' to
  // determine styling.  message is the prompt displayed.  onYes is a callback
  // executed if the user confirms.  onCancel simply closes the modal.
  function showConfirmModal(type, message, onYes){
    const existing = document.querySelector('.slc-confirm-overlay');
    if(existing) existing.remove();
    const overlay = document.createElement('div');
    overlay.className = 'slc-confirm-overlay';
    const box = document.createElement('div');
    box.className = 'slc-confirm-box ' + (type === 'delete' ? 'slc-confirm-red' : 'slc-confirm-yellow');
    box.innerHTML = '<div>'+escapeHtml(message)+'</div>';
    const buttons = document.createElement('div');
    buttons.className = 'slc-confirm-buttons';
    const yesBtn = document.createElement('button');
    yesBtn.className = 'slc-confirm-yes';
    yesBtn.textContent = 'Sí';
    const noBtn  = document.createElement('button');
    noBtn.className  = 'slc-confirm-no';
    noBtn.textContent  = 'No';
    buttons.appendChild(yesBtn);
    buttons.appendChild(noBtn);
    box.appendChild(buttons);
    overlay.appendChild(box);
    document.body.appendChild(overlay);
    yesBtn.addEventListener('click', function(){ overlay.remove(); onYes(); });
    noBtn.addEventListener('click', function(){ overlay.remove(); });
    overlay.addEventListener('click', function(ev){ if(ev.target === overlay) overlay.remove(); });
  }
  // Initialize each chat instance on the page
  document.querySelectorAll('.slc-chat-shell').forEach(function(root){
    if (root.dataset.slcInited==='1') return; root.dataset.slcInited='1';
    const room        = root.dataset.room;
    const max         = parseInt(root.dataset.max || '100', 10);
    // Always require the user to join by entering a nickname and accepting rules.
    // We ignore the data-require-join attribute because the UI design requires
    // a nickname and rule acceptance in all cases.  The overlay will be shown
    // whenever a user is not already stored in localStorage.
    const messagesEl  = root.querySelector('.slc-messages');
    const inputEl     = root.querySelector('.slc-input');
    const sendBtn     = root.querySelector('.slc-send');
    const countEl     = root.querySelector('.slc-count');
    const btnImg      = root.querySelector('.slc-choose-image');
    const btnFile     = root.querySelector('.slc-choose-file');
    const btnVideo    = root.querySelector('.slc-choose-video');
    const inImg       = root.querySelector('.slc-input-image');
    const inFile      = root.querySelector('.slc-input-file');
    const inVideo     = root.querySelector('.slc-input-video');
    const composer    = root.querySelector('.slc-composer');
    let pendingAttachment = null;
    let user = null;
    const storageKey  = 'slc_user_'+room;
    // Try to restore previous session user
    try{
      const saved = localStorage.getItem(storageKey);
      if(saved) user = JSON.parse(saved);
    }catch(e){ user = null; }
    // Provide a random avatar/color if none saved
    function genDefaultUser(){
      const rndColor  = Math.floor(Math.random() * SLC.avatars.length);
      const avColor   = SLC.avatars[rndColor];
      // MODIFICADO: Elegir una figura aleatoria de la lista de figuras para ese color
      const rndFigure = Math.floor(Math.random() * avColor.figures.length);
      const avFigure  = avColor.figures[rndFigure];
      // MODIFICADO: Devolver también la figure_id
      return { nick:'Invitado', avatar: avColor.id, color: avColor.color, figure_id: avFigure };
    }
    // Display overlay prompting the user to join; Figma style
    function showJoinOverlay(){
      const overlay = document.createElement('div');
      overlay.className = 'slc-join-overlay';
      overlay.innerHTML = `
        <h3>Únete a la conversación en tiempo real</h3>
        <div class="slc-join-subtext">Tu privacidad está protegida. No necesitas registrarte ni compartir tu correo.</div>
        <label>Nombre o Nickname (máx. 15)
          <input type="text" class="slc-join-nick" maxlength="15" placeholder="Ej: Carlos">
        </label>
        <span class="slc-rules-toggle">Normas del Chat</span>
        <div class="slc-terms">
          <input type="checkbox" class="slc-join-accept"> He leído y acepto las normas del chat.
        </div>
        <button type="button" class="slc-enter-btn">Entrar al chat</button>
      `;
      root.style.position = 'relative';
      root.appendChild(overlay);
      // Normas modal
      const rulesToggle = overlay.querySelector('.slc-rules-toggle');
      rulesToggle.addEventListener('click', function(){
        showNormasModal();
      });
      // Handle join button
      overlay.querySelector('.slc-enter-btn').addEventListener('click', function(){
        const nickField = overlay.querySelector('.slc-join-nick');
        const nickVal   = nickField.value.trim();
        const acceptChk = overlay.querySelector('.slc-join-accept');
        if(nickVal.length < 2 || nickVal.length > 15){
          alert('El nickname debe tener entre 2 y 15 caracteres.');
          return;
        }
        if(!acceptChk.checked){
          alert('Debes aceptar las normas para entrar al chat.');
          return;
        }
        // MODIFICADO: Asignar color y figura aleatoria al unirse
        const rndColor  = Math.floor(Math.random() * SLC.avatars.length);
        const avColor   = SLC.avatars[rndColor];
        const rndFigure = Math.floor(Math.random() * avColor.figures.length);
        const avFigure  = avColor.figures[rndFigure];
        user = { nick: nickVal, avatar: avColor.id, color: avColor.color, figure_id: avFigure }; // NUEVO: figure_id
        try{ localStorage.setItem(storageKey, JSON.stringify(user)); }catch(e){}
        root.removeChild(overlay);
        startChat();
      });
    }
    // Build user info row with greeting and avatar button, plus vertical palette
    // Build user info row with greeting and avatar button, plus avatar picker overlay
    function createUserUI(){
      // Eliminar cualquier UI previa
      const old = root.querySelector('.slc-user-info');
      if(old) old.remove();

      const info = document.createElement('div');
      info.className = 'slc-user-info';

      const avatar_img_url = getAvatarUrl(user.avatar, user.figure_id || 'icono1');
      info.innerHTML =
        '<div class="slc-user-greeting">Hola! '+escapeHtml(user.nick)+'</div>'+
        '<div class="slc-avatar-btn"><img src="'+avatar_img_url+'" alt="Avatar"></div>';

      root.insertBefore(info, composer);

      const avatarBtn = info.querySelector('.slc-avatar-btn');
      avatarBtn.style.background = user.color;

      // ------ OVERLAY CON TODA LA GRILLA DE ICONOS ------
      function openAvatarOverlay(){
        const existing = document.querySelector('.slc-avatar-overlay');
        if(existing) existing.remove();

        const overlay = document.createElement('div');
        overlay.className = 'slc-avatar-overlay';

        const inner = document.createElement('div');
        inner.className = 'slc-avatar-overlay-inner';

        const grid = document.createElement('div');
        grid.className = 'slc-avatar-grid';

        // --- GRILLA COMPLETA DE ICONOS ---
        SLC.avatars.forEach(function(avColor){
            avColor.figures.forEach(function(figId){

                const opt = document.createElement('div');
                opt.className = 'slc-avatar-option';
                opt.style.background = avColor.color;   // círculo de color

                const img = document.createElement('img');
                img.src = getAvatarUrl(avColor.id, figId);
                img.alt = 'Avatar';
                opt.appendChild(img);

                // Marcar activo
                if(avColor.id === user.avatar && figId === user.figure_id){
                    opt.classList.add('slc-avatar-active');
                }

                // Clic: seleccionar avatar
                opt.addEventListener('click', function(){
                    user.avatar    = avColor.id;
                    user.color     = avColor.color;
                    user.figure_id = figId;

                    // Actualizar avatar del usuario
                    avatarBtn.style.background = user.color;
                    avatarBtn.querySelector('img').src = getAvatarUrl(user.avatar, user.figure_id);

                    try{ localStorage.setItem(storageKey, JSON.stringify(user)); }catch(e){}

                    overlay.remove();
                });

                grid.appendChild(opt);
            });
        });

        const closeBtn = document.createElement('div');
        closeBtn.className = 'slc-avatar-closebtn';
        closeBtn.textContent = '✕';
        closeBtn.addEventListener('click', function(){ overlay.remove(); });

        inner.appendChild(grid);
        inner.appendChild(closeBtn);
        overlay.appendChild(inner);
        document.body.appendChild(overlay);

        overlay.addEventListener('click', function(ev){
            if(ev.target === overlay) overlay.remove();
        });
      }


      // Abrir overlay al hacer clic en el muñequito grande
      avatarBtn.addEventListener('click', openAvatarOverlay);
    }


    // Ban overlay functions
    let banOverlay = null;
    function showBanOverlay(untilTs){
      if(banOverlay) banOverlay.remove();
      banOverlay = document.createElement('div');
      banOverlay.className = 'slc-ban-overlay';
      const untilDate = new Date(untilTs*1000);
      const untilStr  = untilDate.toLocaleString();
      banOverlay.innerHTML = '<div class="slc-ban-message">Tu acceso al chat ha sido temporalmente suspendido.<br>Puedes volver a participar el '+untilStr+'</div>';
      root.style.position = 'relative';
      root.appendChild(banOverlay);
      if(composer) composer.style.display = 'none';
    }
    function hideBanOverlay(){
      if(banOverlay){ banOverlay.remove(); banOverlay = null; }
      if(composer) composer.style.display = '';
    }
    // Refresh the chat: update ban status, fetch messages and attach admin actions
    function refresh(){
      // Check ban
      wp.apiFetch({ url:SLC.root+'/status?_cb='+Date.now() }).then(function(st){
        const now = Math.floor(Date.now()/1000);
        if(st && st.banned_until && st.banned_until > now){ showBanOverlay(st.banned_until); } else { hideBanOverlay(); }
      });
      // Load messages
      // Request enough messages from the server to include the latest ones.  We
      // include the max value as the limit parameter so the server returns at
      // least that many recent messages.
      wp.apiFetch({ url:SLC.root+'/messages?room='+encodeURIComponent(room)+'&limit='+max+'&_cb='+Date.now() }).then(function(arr){
        const msgs = arr.slice(-max);
        // Build a set of message IDs returned by the server
        const existingIds = new Set();
        msgs.forEach(function(m){ existingIds.add(String(m.id)); });
        msgs.forEach(function(m){
          const msgIdStr = String(m.id);
          const existingEl = messagesEl.querySelector('.slc-msg[data-msg-id="'+msgIdStr+'"]');
          const newHtml  = bubbleHTML(m);
          if(existingEl){
            const tmpDiv = document.createElement('div');
            tmpDiv.innerHTML = newHtml;
            const newEl = tmpDiv.firstElementChild;
            existingEl.replaceWith(newEl);
          } else {
            messagesEl.insertAdjacentHTML('beforeend', newHtml);
          }
        });
        // Scroll to bottom when new messages appear
        messagesEl.scrollTop = messagesEl.scrollHeight;
        // Attach moderation actions for any new elements
        if(SLC.is_admin){
          messagesEl.querySelectorAll('.slc-actions').forEach(function(act){
            const msgId = act.dataset.id;
            const delBtn = act.querySelector('.slc-del-btn');
            const banBtn = act.querySelector('.slc-ban-btn');
            if(delBtn){
              delBtn.addEventListener('click', function(){
                showConfirmModal('delete', '¿Seguro que deseas eliminar este comentario?', function(){
                  wp.apiFetch({ url:SLC.root+'/delete', method:'POST', data:{ id: parseInt(msgId) }, headers:{ 'X-WP-Nonce': SLC.nonce } }).then(function(){ refresh(); });
                });
              });
            }
            if(banBtn){
              banBtn.addEventListener('click', function(){
                showConfirmModal('ban', '¿Expulsar a este usuario por 30 días?', function(){
                  wp.apiFetch({ url:SLC.root+'/ban', method:'POST', data:{ id: parseInt(msgId) }, headers:{ 'X-WP-Nonce': SLC.nonce } }).then(function(){ refresh(); });
                });
              });
            }
          });
        }
      });
    }
    // Update presence count
    function presence(){
      const sendNick = user ? user.nick : 'Invitado';
      wp.apiFetch({ url:SLC.root+'/presence?_cb='+Date.now(), method:'POST', data:{ room: room, nick: sendNick }, headers:{ 'X-WP-Nonce': SLC.nonce } }).then(function(r){ if(r && r.online) countEl.textContent = r.online; });
    }
    // Upload file via REST
    function upload(file, type){
      const fd = new FormData();
      fd.append('file', file);
      fd.append('type', type);
      return fetch(SLC.root+'/upload', { method:'POST', headers:{ 'X-WP-Nonce': SLC.nonce }, body: fd }).then(function(res){ return res.json(); });
    }
    // Send message. Append optimistic bubble, send to backend, then clear input. Do not refresh immediately (auto refresh will run)
    // Send message. Append optimistic bubble, send to backend, then clear input.
    // Eliminamos el mensaje temporal cuando llega la respuesta del servidor
    function sendMessage(){
        const txt = inputEl.value.trim();
        if(!txt && !pendingAttachment) return;

        const nowTs = Math.floor(Date.now()/1000);
        const tmpId = 'tmp-'+nowTs;

        const tmpMsg = {
            id: tmpId,                 // 👈 usamos tmpId
            nick: user.nick,
            color: user.color,
            deleted: false,
            text: txt,
            avatar: user.avatar,
            figure_id: user.figure_id,
            ts: nowTs,
            attachment: pendingAttachment
        };

        // Render optimista
        messagesEl.insertAdjacentHTML('beforeend', bubbleHTML(tmpMsg));
        messagesEl.scrollTop = messagesEl.scrollHeight;

        wp.apiFetch({ 
            url: SLC.root + '/message', 
            method: 'POST', 
            data: { 
            room: room, 
            nick: user.nick, 
            text: txt, 
            color: user.color, 
            avatar: user.avatar, 
            figure_id: user.figure_id,
            attachment: pendingAttachment, 
            nonce: SLC.nonce 
            }, 
            headers: { 'X-WP-Nonce': SLC.nonce } 
        }).then(function(resp){
            // Limpiar input y adjunto
            inputEl.value = '';
            pendingAttachment = null;

            // 🔥 Borrar el mensaje temporal
            const tmpEl = messagesEl.querySelector('.slc-msg[data-msg-id="'+tmpId+'"]');
            if (tmpEl) tmpEl.remove();

            // Actualizar desde el servidor (solo queda el mensaje real)
            refresh();
        }).catch(function(){
            // En error, refrescamos para sincronizar con el servidor
            const tmpEl = messagesEl.querySelector('.slc-msg[data-msg-id="'+tmpId+'"]');
            if (tmpEl) tmpEl.remove();
            refresh();
        });
    }

    // Start chat after user exists. Setup UI, periodic refresh/presence, event handlers
    function startChat(){
      createUserUI();
      refresh();
      presence();
      setInterval(refresh, 3000);
      setInterval(presence, 8000);
      if(sendBtn) sendBtn.addEventListener('click', sendMessage);
      if(inputEl) inputEl.addEventListener('keydown', function(e){ if(e.key==='Enter'){ e.preventDefault(); sendMessage(); } });
      if(btnImg){
        btnImg.addEventListener('click', function(){ inImg.click(); });
        inImg.addEventListener('change', function(){ const f = this.files[0]; if(!f) return; if(f.size > SLC.maxImage){ alert('Imagen muy grande (máx 2MB)'); return; } upload(f,'image').then(function(r){ if(r && r.url){ pendingAttachment = { type:'image', url:r.url, name:r.name }; }}); });
      }
      if(btnFile){
        btnFile.addEventListener('click', function(){ inFile.click(); });
        inFile.addEventListener('change', function(){ const f = this.files[0]; if(!f) return; if(f.size > SLC.maxFile){ alert('Archivo muy grande (máx 5MB)'); return; } upload(f,'file').then(function(r){ if(r && r.url){ pendingAttachment = { type:'file', url:r.url, name:r.name }; }}); });
      }
      if(btnVideo){
        btnVideo.addEventListener('click', function(){ inVideo.click(); });
        inVideo.addEventListener('change', function(){ const f = this.files[0]; if(!f) return; if(f.size > SLC.maxVideo){ alert('Video muy grande (máx 10MB)'); return; } upload(f,'video').then(function(r){ if(r && r.url){ pendingAttachment = { type:'video', url:r.url, name:r.name }; }}); });
      }
    }
    // Decide whether to show join overlay or start automatically.  If the
    // shortcode has require_join="1" or the saved nickname is the default
    // "Invitado", we will discard the stored user and show the join overlay.
    if(user){
      // MODIFICADO: Si se recupera el usuario pero falta figure_id (por ser un usuario antiguo), se asigna uno aleatorio
      if(!user.figure_id){
          const avColor = SLC.avatars.find(a => a.id === user.avatar);
          if(avColor && avColor.figures.length > 0){
              const rndFigure = Math.floor(Math.random() * avColor.figures.length);
              user.figure_id  = avColor.figures[rndFigure];
              // Persist selection
              try{ localStorage.setItem(storageKey, JSON.stringify(user)); }catch(e){}
          }
      }
      const forceJoinAttr = root.dataset.requireJoin === '1';
      const isDefaultNick = user.nick === 'Invitado';
      if(forceJoinAttr || isDefaultNick){
        user = null;
      }
    }
    if(user){
      startChat();
    } else {
      showJoinOverlay();
    }
  });
})();
</script>
<?php
});

// Force no-cache on REST responses (safe, outside class)
if (function_exists('add_action')) {
    add_action('rest_post_dispatch', function($result){
        @header('Cache-Control: no-cache, no-store, must-revalidate');
        @header('Pragma: no-cache');
        @header('Expires: 0');
        return $result;
    }, 15);
}
// Fin de la clase SLC_Plugin_V25, que ya estaba definida al inicio.
