<?php
/**
 * Snippet ID: 103
 * Titulo: Controle financeiro
 * Status: Ativo
 * Escopo: global
 * Modificado em: 2026-12-11 16:43:13
 *
 * Descricao:
 * <p><b>Descrição Funcional:</b> Este é um sistema completo de gestão de contas a receber integrado ao painel do WordPress. Ele permite a conferência, ajuste de valores (taxas/descontos) e o registro de pagamentos parciais ou totais, suportando operações unitárias ou em lote (múltiplos pedidos simultâneos).</p>
 */

/**
 * =============================================================================
 * [SUNDAY] CONTROLE E ACERTO FINANCEIRO (MÚLTIPLOS PAGAMENTOS + DESCONTO + BLING)
 * Versão Otimizada de Alta Performance (HPOS) + Exportação Excel (.CSV) e PDF:
 * - Filtro de Data Inteligente (Hoje / 7d / 30d / Mês / Personalizado)
 * - Filtro Antes do Acerto (Pendentes) e Depois do Acerto (Concluídos / Todos)
 * - Exportação direta para Excel (.CSV compatível com Excel PT-BR) e Relatório PDF
 * - Segregação de funções e travas anti-fraude integradas ao Snippet #131
 * =============================================================================
 */

function limpar_valor_moeda_php( $valorFormatado ) {
    if ( empty( $valorFormatado ) || ! is_string( $valorFormatado ) ) {
        return 0.0;
    }
    $trim = trim( preg_replace( '/^R\$\s*/i', '', trim( $valorFormatado ) ) );
    if ( preg_match( '/^\d+\.\d{1,2}$/', $trim ) ) {
        return max( 0.0, (float) $trim );
    }
    $valorLimpo = preg_replace( '/[^\d,]/', '', $valorFormatado );
    $valorLimpo = str_replace( ',', '.', $valorLimpo );
    return max( 0.0, (float) $valorLimpo );
}

/**
 * 0.5. Busca AJAX de produto por SKU ou nome para preencher Troca de Mercadoria.
 */
add_action( 'wp_ajax_sunday_buscar_produto_troca', function() {
    check_ajax_referer( 'sunday_buscar_produto_troca', '_ajax_nonce' );
    if ( ! current_user_can( 'edit_shop_orders' ) || ! function_exists( 'sunday_usuario_pode_acessar_financeiro' ) || ! sunday_usuario_pode_acessar_financeiro() ) {
        wp_send_json_error( array( 'msg' => 'Sem permissão.' ), 403 );
    }
    $termo = sanitize_text_field( wp_unslash( $_GET['q'] ?? '' ) );
    if ( mb_strlen( $termo ) < 2 ) {
        wp_send_json_success( array() );
    }
    global $wpdb;
    $like = '%' . $wpdb->esc_like( $termo ) . '%';
    $ids  = $wpdb->get_col(
        $wpdb->prepare(
            "SELECT DISTINCT p.ID
             FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} pm_sku ON (pm_sku.post_id = p.ID AND pm_sku.meta_key = '_sku')
             WHERE p.post_type IN ('product', 'product_variation')
               AND p.post_status = 'publish'
               AND (p.post_title LIKE %s OR pm_sku.meta_value LIKE %s)
             ORDER BY (pm_sku.meta_value = %s) DESC, p.ID DESC
             LIMIT 12",
            $like, $like, $termo
        )
    );
    $itens = array();
    foreach ( (array) $ids as $pid ) {
        $prod = wc_get_product( (int) $pid );
        if ( ! $prod ) continue;
        $preco = (float) $prod->get_price();
        if ( $preco <= 0 ) {
            $preco = (float) $prod->get_regular_price();
        }
        $itens[] = array(
            'id'    => $prod->get_id(),
            'sku'   => (string) $prod->get_sku(),
            'nome'  => wp_strip_all_tags( $prod->get_name() ),
            'preco' => round( $preco, 2 ),
        );
    }
    wp_send_json_success( $itens );
} );

/**
 * 1. Registra o menu "Financeiro" para Administrador, Dono, Estoque e Lojista.
 */
function sunday_usuario_pode_acessar_financeiro( $usuario = null ) {
    if ( ! $usuario ) {
        $usuario = wp_get_current_user();
    }
    if ( ! $usuario || empty( $usuario->roles ) ) {
        return false;
    }
    $roles     = array_map( 'strtolower', (array) $usuario->roles );
    $whitelist = array( 'administrator', 'dono', 'shop_manager', 'estoque', 'lojista' );
    foreach ( $whitelist as $role_permitida ) {
        if ( in_array( $role_permitida, $roles, true ) ) {
            return true;
        }
    }
    return false;
}

function adicionar_paginas_financeiro_menu_diaadia() {
    if ( ! sunday_usuario_pode_acessar_financeiro() ) {
        return;
    }
    $permissao = 'edit_shop_orders';

    add_menu_page(
        'Financeiro da Loja',
        'Financeiro',
        $permissao,
        'financeiro-loja',
        'renderizar_pagina_listagem_financeiro_diaadia',
        'dashicons-money-alt',
        26
    );

    add_submenu_page(
        null,
        'Acerto Financeiro',
        'Acerto Financeiro',
        $permissao,
        'financeiro-loja-acerto',
        'renderizar_pagina_acerto_financeiro_diaadia'
    );

    add_submenu_page(
        null,
        'Nova Venda Direta da Loja',
        'Venda Direta da Loja',
        $permissao,
        'financeiro-loja-venda-direta',
        'renderizar_pagina_venda_direta_loja_diaadia'
    );

    add_submenu_page(
        null,
        'Corrigir / Retificar Pagamento',
        'Retificar Pagamento',
        $permissao,
        'financeiro-loja-retificar',
        'renderizar_pagina_retificar_pagamento_diaadia'
    );
}
add_action( 'admin_menu', 'adicionar_paginas_financeiro_menu_diaadia' );

/**
 * 2. Verifica se o usuário tem visão global (Administrador, Dono, Gerente ou Estoque).
 */
function sunday_usuario_tem_visao_global_financeiro( $usuario = null ) {
    if ( ! $usuario ) {
        $usuario = wp_get_current_user();
    }
    if ( ! $usuario || empty( $usuario->roles ) ) {
        return false;
    }
    $roles          = array_map( 'strtolower', (array) $usuario->roles );
    $perfis_globais = array( 'administrator', 'dono', 'shop_manager', 'estoque' );
    foreach ( $perfis_globais as $perfil ) {
        if ( in_array( $perfil, $roles, true ) ) {
            return true;
        }
    }
    return false;
}

/**
 * 3. Retorna a área fixa do lojista ('L1' ou 'L3'), ou '' se o usuário tiver visão global.
 */
function sunday_obter_area_restrita_usuario( $usuario = null ) {
    if ( ! $usuario ) {
        $usuario = wp_get_current_user();
    }
    if ( sunday_usuario_tem_visao_global_financeiro( $usuario ) ) {
        return '';
    }
    if ( function_exists( 'sunday_obter_area_usuario' ) ) {
        return sunday_obter_area_usuario( $usuario );
    }
    $email_usuario        = strtolower( trim( $usuario->user_email ?? '' ) );
    $emails_permitidos_l3 = array( 'sundayacessory.pedrovicente@gmail.com', 'loja3.sunday@gmail.com' );
    if ( in_array( $email_usuario, $emails_permitidos_l3, true ) ) {
        return 'L3';
    }
    return 'L1';
}

function sunday_usuario_eh_apenas_estoque( $usuario = null ) {
    if ( ! $usuario ) {
        $usuario = wp_get_current_user();
    }
    if ( ! $usuario || empty( $usuario->roles ) ) {
        return false;
    }
    $roles = array_map( 'strtolower', (array) $usuario->roles );
    if ( in_array( 'administrator', $roles, true ) || in_array( 'dono', $roles, true ) || in_array( 'shop_manager', $roles, true ) ) {
        return false;
    }
    return in_array( 'estoque', $roles, true );
}

function sunday_pedido_no_mes_atual( $pedido ) {
    if ( ! $pedido || ! is_a( $pedido, 'WC_Order' ) ) {
        return false;
    }
    $dt = $pedido->get_date_created();
    if ( ! $dt ) {
        return false;
    }
    try {
        $dt_brt = clone $dt;
        $dt_brt->setTimezone( new DateTimeZone( 'America/Sao_Paulo' ) );
        return ( $dt_brt->format( 'Y-m' ) === current_time( 'Y-m' ) );
    } catch ( Exception $e ) {
        return ( $dt->format( 'Y-m' ) === current_time( 'Y-m' ) );
    }
}

/**
 * 4. Registra cada parcela de pagamento no pedido (Postmeta + HPOS Meta + Resumo para o Bling).
 */
function sunday_resolver_data_fechamento_post( $usuario_atual ) {
    $hoje_local = current_time( 'Y-m-d' );
    $raw        = isset( $_POST['data_fechamento'] ) ? sanitize_text_field( wp_unslash( $_POST['data_fechamento'] ) ) : $hoje_local;
    if ( $raw === '' ) {
        $raw = $hoje_local;
    }
    if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ) {
        return new WP_Error( 'data_invalida', 'Data do fechamento inválida. Utilize o formato AAAA-MM-DD.' );
    }
    $ts_check = strtotime( $raw . ' 12:00:00' );
    if ( ! $ts_check || gmdate( 'Y-m-d', $ts_check ) !== $raw ) {
        return new WP_Error( 'data_invalida', 'Data do fechamento inválida.' );
    }
    if ( $raw > $hoje_local ) {
        return new WP_Error( 'data_futura', 'A Data do Fechamento / Recebimento não pode ser futura (máximo: hoje, ' . date_i18n( 'd/m/Y', strtotime( $hoje_local ) ) . ').' );
    }
    if ( ! sunday_usuario_tem_visao_global_financeiro( $usuario_atual ) ) {
        $inicio_mes = gmdate( 'Y-m-01', strtotime( $hoje_local ) );
        if ( $raw < $inicio_mes ) {
            return new WP_Error( 'mes_fechado', 'Lojas podem informar datas de fechamento apenas dentro do mês atual (a partir de ' . date_i18n( 'd/m/Y', strtotime( $inicio_mes ) ) . '). Para datas de meses anteriores, solicite à Gerência/Admin.' );
        }
    }
    $eh_retroativa = ( $raw !== $hoje_local );
    $hora_local    = current_time( 'H:i:s' );
    $local_dt      = $raw . ' ' . $hora_local;
    $utc_dt        = get_gmt_from_date( $local_dt );
    return array(
        'data_ymd'   => $raw,
        'local_dt'   => $local_dt,
        'utc_dt'     => $utc_dt,
        'retroativa' => $eh_retroativa,
    );
}

function registrar_pagamento_para_pedido_diaadia( $pedido_id, $valor, $forma_pagamento, $instituicao = '', $representante = '', $data_utc_override = null ) {
    if ( ! $pedido_id || ! is_numeric( $valor ) || $valor <= 0 || empty( $forma_pagamento ) ) {
        return false;
    }
    $pedido = wc_get_order( $pedido_id );
    if ( ! $pedido ) {
        return false;
    }

    $data_utc = ( is_string( $data_utc_override ) && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $data_utc_override ) )
        ? $data_utc_override
        : current_time( 'mysql', 1 );

    $transacao = array(
        'valor'           => floatval( $valor ),
        'forma_pagamento' => sanitize_text_field( $forma_pagamento ),
        'data_utc'        => $data_utc,
        'usuario_id'      => get_current_user_id(),
    );
    if ( ! empty( $instituicao ) ) {
        $transacao['instituicao'] = sanitize_text_field( $instituicao );
    }
    if ( ! empty( $representante ) ) {
        $transacao['representante'] = sanitize_text_field( $representante );
    }

    add_post_meta( $pedido_id, '_transacao_pagamento', $transacao, false );
    $pedido->add_meta_data( '_transacao_pagamento', $transacao, false );
    $pedido->save_meta_data();

    $nota_partes = array();
    if ( ! empty( $instituicao ) ) {
        $nota_partes[] = "Inst: {$transacao['instituicao']}";
    }
    if ( ! empty( $representante ) ) {
        $nota_partes[] = "Resp: {$transacao['representante']}";
    }

    $nota_extra = ! empty( $nota_partes ) ? ' (' . implode( ', ', $nota_partes ) . ')' : '';
    $nota       = sprintf( 'Pagamento de %s registrado via %s%s.', wc_price( $valor ), $transacao['forma_pagamento'], $nota_extra );

    $pedido->add_order_note( $nota );

    return true;
}

/**
 * 5. Retorna todos os pagamentos registrados para um pedido.
 */
function listar_pagamentos_de_pedido_diaadia( $pedido_id ) {
    if ( ! $pedido_id ) {
        return array();
    }
    $pagamentos = get_post_meta( $pedido_id, '_transacao_pagamento', false );
    return is_array( $pagamentos ) ? $pagamentos : array();
}

/**
 * 6. Formata texto resumido dos pagamentos de um pedido.
 */
function sunday_obter_texto_resumo_pagamentos( $pedido_id ) {
    $pagamentos = listar_pagamentos_de_pedido_diaadia( $pedido_id );
    if ( empty( $pagamentos ) ) {
        $id_lider = get_post_meta( $pedido_id, '_pedido_lider_acerto', true );
        if ( $id_lider ) {
            return 'Acerto em Lote (Líder #' . $id_lider . ')';
        }
        return '—';
    }
    $partes = array();
    foreach ( $pagamentos as $pg ) {
        $forma = $pg['forma_pagamento'] ?? 'Pagamento';
        if ( ! empty( $pg['instituicao'] ) ) {
            $forma .= ' (' . $pg['instituicao'] . ')';
        }
        $valor_fmt = 'R$ ' . number_format( (float) ( $pg['valor'] ?? 0 ), 2, ',', '.' );
        $partes[]  = "{$forma}: {$valor_fmt}";
    }
    return implode( ' | ', $partes );
}

/**
 * 7. Calcula o total de desconto aplicado no pedido (via fee negativa "Desconto de Venda").
 */
function sunday_obter_frete_apartado( $pedido_id ) {
    $val = get_post_meta( $pedido_id, '_frete_apartado_sunday', true );
    if ( $val === '' || $val === false ) {
        $ord = wc_get_order( $pedido_id );
        $val = $ord ? $ord->get_meta( '_frete_apartado_sunday', true ) : 0;
    }
    return max( 0.0, (float) $val );
}

function sunday_obter_valor_mercadoria_loja( $pedido_id ) {
    $val = get_post_meta( $pedido_id, '_valor_mercadoria_loja', true );
    return $val ? (float) $val : 0.0;
}

function sunday_obter_valor_devolucao_itens( $pedido_id ) {
    $val = get_post_meta( $pedido_id, '_valor_devolucao_itens', true );
    return $val ? (float) $val : 0.0;
}

function sunday_obter_total_desconto_acerto( $pedido ) {
    if ( ! $pedido || ! is_a( $pedido, 'WC_Order' ) ) {
        return 0.0;
    }
    $desconto = 0.0;
    foreach ( $pedido->get_fees() as $fee ) {
        $val  = (float) $fee->get_total();
        $nome = (string) $fee->get_name();
        // Identifica como desconto se for taxa negativa e NÃO iniciar com 'Devolu' (Devolução / Item Cancelado)
        if ( $val < 0 && stripos( $nome, 'Devolu' ) !== 0 ) {
            $desconto += abs( $val );
        }
    }
    return $desconto;
}

/**
 * 8. Atualiza o resumo de formas de pagamento e descontos no objeto HPOS do pedido para leitura nativa do Bling.
 */
function sunday_atualizar_resumo_pagamento_bling( $pedido ) {
    if ( ! $pedido || ! is_a( $pedido, 'WC_Order' ) ) {
        return;
    }
    $resumo_texto = sunday_obter_texto_resumo_pagamentos( $pedido->get_id() );
    if ( $resumo_texto === '—' ) {
        $pedido->set_payment_method_title( '' );
        $pedido->delete_meta_data( '_resumo_pagamentos_sunday' );
        delete_post_meta( $pedido->get_id(), '_resumo_pagamentos_sunday' );
        return;
    }

    $pedido->set_payment_method_title( $resumo_texto );
    $pedido->update_meta_data( '_resumo_pagamentos_sunday', $resumo_texto );
    update_post_meta( $pedido->get_id(), '_resumo_pagamentos_sunday', $resumo_texto );
}

/**
 * 8.5. Comprovantes e Extratos Privados (Pasta isolada sem miniaturas = 1 Inode por arquivo + compressão automática).
 */
function sunday_diretorio_comprovantes_base() {
    $parent_root = dirname( untrailingslashit( ABSPATH ) );
    if ( ! empty( $parent_root ) && @is_writable( $parent_root ) ) {
        $base = trailingslashit( $parent_root ) . 'sunday-comprovantes';
    } else {
        $base = trailingslashit( WP_CONTENT_DIR ) . 'uploads/sunday-comprovantes';
    }
    if ( ! file_exists( $base ) ) {
        wp_mkdir_p( $base );
    }
    $htaccess = $base . '/.htaccess';
    if ( ! file_exists( $htaccess ) ) {
        @file_put_contents( $htaccess, "Order Deny,Allow\nDeny from all\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n" );
    }
    $index = $base . '/index.php';
    if ( ! file_exists( $index ) ) {
        @file_put_contents( $index, "<?php // Silence is golden.\n" );
    }
    return $base;
}

function sunday_listar_comprovantes_pedido( $pedido_id ) {
    if ( ! $pedido_id ) {
        return array();
    }
    $itens = get_post_meta( $pedido_id, '_comprovante_pagamento_sunday', false );
    return is_array( $itens ) ? $itens : array();
}

function sunday_url_ver_comprovante( $pedido_id, $cid ) {
    return wp_nonce_url(
        admin_url( 'admin.php?page=financeiro-loja&sunday_ver_comprovante=1&pedido_id=' . intval( $pedido_id ) . '&cid=' . rawurlencode( $cid ) ),
        'sunday_ver_comp_' . intval( $pedido_id )
    );
}

function sunday_renderizar_badges_comprovantes( $pedido_id ) {
    $comps = sunday_listar_comprovantes_pedido( $pedido_id );
    if ( empty( $comps ) ) {
        return '';
    }
    $html = '<div style="margin-top:4px; display:flex; flex-wrap:wrap; gap:4px;">';
    foreach ( $comps as $idx => $c ) {
        if ( empty( $c['id'] ) ) {
            continue;
        }
        $url   = sunday_url_ver_comprovante( $pedido_id, $c['id'] );
        $is_pd = ( ( $c['mime'] ?? '' ) === 'application/pdf' );
        $icon  = $is_pd ? '📄' : '📎';
        $lbl   = $icon . ' Comprovante ' . ( $idx + 1 );
        $title = ( $c['nome_orig'] ?? 'Arquivo' ) . ( ! empty( $c['usuario'] ) ? ' — enviado por ' . $c['usuario'] : '' );
        $html .= '<a href="' . esc_url( $url ) . '" target="_blank" title="' . esc_attr( $title ) . '" style="display:inline-block; padding:2px 7px; border-radius:4px; background:#eff6ff; border:1px solid #93c5fd; color:#1d4ed8; font-size:11px; font-weight:700; text-decoration:none;">' . esc_html( $lbl ) . '</a>';
    }
    $html .= '</div>';
    return $html;
}

function sunday_processar_upload_comprovantes( $pedido_id, $field_name = 'comprovantes_pagamento' ) {
    if ( ! $pedido_id || empty( $_FILES[ $field_name ] ) || empty( $_FILES[ $field_name ]['name'] ) ) {
        return 0;
    }
    $files = $_FILES[ $field_name ];
    $names = is_array( $files['name'] ) ? $files['name'] : array( $files['name'] );
    $tmps  = is_array( $files['tmp_name'] ) ? $files['tmp_name'] : array( $files['tmp_name'] );
    $errs  = is_array( $files['error'] ) ? $files['error'] : array( $files['error'] );
    $sizes = is_array( $files['size'] ) ? $files['size'] : array( $files['size'] );

    $base_dir = sunday_diretorio_comprovantes_base();
    $sub_dir  = gmdate( 'Y/m' );
    $dest_dir = $base_dir . '/' . $sub_dir;
    if ( ! file_exists( $dest_dir ) ) {
        wp_mkdir_p( $dest_dir );
    }

    $allowed_mimes = array(
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
        'pdf'  => 'application/pdf',
    );

    $usuario = wp_get_current_user();
    $op_nome = $usuario ? $usuario->display_name : 'Sistema';
    $pedido  = wc_get_order( $pedido_id );
    $salvos  = 0;

    foreach ( $names as $i => $orig_name ) {
        if ( empty( $orig_name ) || ( $errs[ $i ] ?? UPLOAD_ERR_NO_FILE ) !== UPLOAD_ERR_OK ) {
            continue;
        }
        $tmp_path = $tmps[ $i ] ?? '';
        $fsize    = intval( $sizes[ $i ] ?? 0 );
        if ( empty( $tmp_path ) || ! is_uploaded_file( $tmp_path ) || $fsize <= 0 || $fsize > 10 * 1024 * 1024 ) {
            continue;
        }

        $ext = strtolower( pathinfo( $orig_name, PATHINFO_EXTENSION ) );
        if ( ! isset( $allowed_mimes[ $ext ] ) ) {
            continue;
        }

        $real_mime = '';
        if ( function_exists( 'mime_content_type' ) ) {
            $real_mime = (string) @mime_content_type( $tmp_path );
        }
        if ( empty( $real_mime ) ) {
            $ft        = wp_check_filetype_and_ext( $tmp_path, $orig_name, $allowed_mimes );
            $real_mime = $ft['type'] ?: $allowed_mimes[ $ext ];
        }
        if ( ! in_array( $real_mime, array_values( $allowed_mimes ), true ) ) {
            continue;
        }

        $token     = wp_generate_password( 10, false, false );
        $stamp     = gmdate( 'Ymd-His' );
        $is_img    = ( strpos( $real_mime, 'image/' ) === 0 );
        $final_ext = $ext;
        $final_mime = $real_mime;
        $saved_ok  = false;

        // Comprime imagens grandes automaticamente para JPG leve (~150KB) = 1 único Inode, sem miniaturas
        if ( $is_img && function_exists( 'imagecreatetruecolor' ) && function_exists( 'imagejpeg' ) ) {
            $src = null;
            if ( $real_mime === 'image/jpeg' && function_exists( 'imagecreatefromjpeg' ) ) {
                $src = @imagecreatefromjpeg( $tmp_path );
            } elseif ( $real_mime === 'image/png' && function_exists( 'imagecreatefrompng' ) ) {
                $src = @imagecreatefrompng( $tmp_path );
            } elseif ( $real_mime === 'image/webp' && function_exists( 'imagecreatefromwebp' ) ) {
                $src = @imagecreatefromwebp( $tmp_path );
            }
            if ( $src ) {
                $w = imagesx( $src );
                $h = imagesy( $src );
                $max_dim = 1600;
                $nw = $w;
                $nh = $h;
                if ( $w > $max_dim || $h > $max_dim ) {
                    $ratio = min( $max_dim / $w, $max_dim / $h );
                    $nw = max( 1, (int) round( $w * $ratio ) );
                    $nh = max( 1, (int) round( $h * $ratio ) );
                }
                $dst = imagecreatetruecolor( $nw, $nh );
                $white = imagecolorallocate( $dst, 255, 255, 255 );
                imagefill( $dst, 0, 0, $white );
                imagecopyresampled( $dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h );
                $final_ext  = 'jpg';
                $final_mime = 'image/jpeg';
                $rel_path   = $sub_dir . '/pedido-' . intval( $pedido_id ) . '-' . $stamp . '-' . $token . '.' . $final_ext;
                $full_path  = $base_dir . '/' . $rel_path;
                $saved_ok   = @imagejpeg( $dst, $full_path, 78 );
                imagedestroy( $src );
                imagedestroy( $dst );
            }
        }

        if ( ! $saved_ok ) {
            $rel_path  = $sub_dir . '/pedido-' . intval( $pedido_id ) . '-' . $stamp . '-' . $token . '.' . $final_ext;
            $full_path = $base_dir . '/' . $rel_path;
            $saved_ok  = @move_uploaded_file( $tmp_path, $full_path );
        }

        if ( $saved_ok && file_exists( $full_path ) ) {
            $cid   = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'comp_', true );
            $bytes = (int) @filesize( $full_path );
            $meta_item = array(
                'id'         => $cid,
                'arquivo'    => $rel_path,
                'nome_orig'  => sanitize_file_name( $orig_name ),
                'mime'       => $final_mime,
                'tamanho'    => $bytes,
                'data_utc'   => current_time( 'mysql', 1 ),
                'usuario_id' => get_current_user_id(),
                'usuario'    => $op_nome,
            );
            add_post_meta( $pedido_id, '_comprovante_pagamento_sunday', $meta_item, false );
            if ( $pedido ) {
                $pedido->add_meta_data( '_comprovante_pagamento_sunday', $meta_item, false );
                $pedido->save_meta_data();
                $kb = max( 1, (int) round( $bytes / 1024 ) );
                $pedido->add_order_note( sprintf( '📎 COMPROVANTE ANEXADO: %s (%d KB) enviado por %s.', $meta_item['nome_orig'], $kb, $op_nome ) );
            }
            $salvos++;
        }
    }

    return $salvos;
}

/**
 * 9. Verifica se o usuário atual pode visualizar o pedido na fila do Financeiro.
 */
function verificar_permissao_visualizacao_pedido_diaadia( $pedido, $usuario = null ) {
    if ( ! $usuario ) {
        $usuario = wp_get_current_user();
    }
    if ( ! $pedido || ! $usuario || ! $usuario->exists() || ! sunday_usuario_pode_acessar_financeiro( $usuario ) ) {
        return false;
    }
    if ( sunday_usuario_tem_visao_global_financeiro( $usuario ) ) {
        return true;
    }

    $area_pedido = get_post_meta( $pedido->get_id(), '_area_pedido', true );
    if ( empty( $area_pedido ) ) {
        if ( function_exists( 'sunday_inferir_area_pedido' ) ) {
            $area_pedido = sunday_inferir_area_pedido( $pedido );
        } else {
            $cid_ped     = (int) $pedido->get_customer_id();
            $email_ped   = strtolower( trim( (string) $pedido->get_billing_email() ) );
            $area_pedido = ( in_array( $cid_ped, array( 6, 3572 ), true ) || in_array( $email_ped, array( 'sundayacessory.pedrovicente@gmail.com', 'loja3.sunday@gmail.com' ), true ) ) ? 'L3' : 'L1';
        }
    }
    $roles_usuario = array_map( 'strtolower', (array) $usuario->roles );
    $area_usuario  = sunday_obter_area_restrita_usuario( $usuario );

    $pode_ver_l3 = ( $area_pedido === 'L3' && $area_usuario === 'L3' );
    $pode_ver_l1 = ( $area_pedido === 'L1' && in_array( 'lojista', $roles_usuario, true ) && $area_usuario === 'L1' );

    return ( $pode_ver_l3 || $pode_ver_l1 );
}

/**
 * 10. Exibe caixa com o Histórico de Pagamentos dentro da tela de detalhes do pedido no WooCommerce.
 */
add_action( 'woocommerce_admin_order_data_after_payment_info', function( $order ) {
    $pagamentos = listar_pagamentos_de_pedido_diaadia( $order->get_id() );
    $comps      = sunday_listar_comprovantes_pedido( $order->get_id() );
    if ( empty( $pagamentos ) && empty( $comps ) ) {
        return;
    }
    echo '<div style="margin-top:12px; padding:10px; background:#f0fdf4; border:1px solid #bbf7d0; border-left:4px solid #16a34a; border-radius:4px; font-size:12px;">';
    if ( ! empty( $pagamentos ) ) {
        echo '<strong>💠 Pagamentos Registrados no Acerto Financeiro:</strong><ul style="margin:6px 0 0 16px;">';
        foreach ( $pagamentos as $pg ) {
            $inst = ! empty( $pg['instituicao'] ) ? ' (' . esc_html( $pg['instituicao'] ) . ')' : '';
            echo '<li><strong>' . esc_html( $pg['forma_pagamento'] ) . $inst . ':</strong> ' . wc_price( $pg['valor'] ) . '</li>';
        }
        echo '</ul>';
    }
    if ( ! empty( $comps ) ) {
        echo '<div style="margin-top:8px;"><strong>📎 Comprovantes / Extratos Anexados (' . count( $comps ) . '):</strong>' . sunday_renderizar_badges_comprovantes( $order->get_id() ) . '</div>';
    }
    echo '</div>';
} );

/**
 * 11. Função central que monta a query SQL filtrada (usada tanto pela listagem quanto pelas exportações Excel e PDF).
 */
function sunday_consultar_pedidos_financeiro_filtrados( $args = array() ) {
    global $wpdb;
    $usuario_atual = wp_get_current_user();
    $visao_global  = sunday_usuario_tem_visao_global_financeiro( $usuario_atual );
    $area_restrita = sunday_obter_area_restrita_usuario( $usuario_atual );

    $periodo     = $args['periodo'] ?? ( isset( $_GET['periodo'] ) ? sanitize_text_field( wp_unslash( $_GET['periodo'] ) ) : '7d' );
    $tipo_data   = $args['tipo_data'] ?? ( isset( $_GET['tipo_data'] ) ? sanitize_key( wp_unslash( $_GET['tipo_data'] ) ) : 'criacao' );
    if ( ! in_array( $tipo_data, array( 'criacao', 'fechamento', 'estoque' ), true ) ) {
        $tipo_data = 'criacao';
    }
    $data_inicio = $args['data_inicio'] ?? ( isset( $_GET['data_inicio'] ) ? sanitize_text_field( wp_unslash( $_GET['data_inicio'] ) ) : '' );
    $data_fim    = $args['data_fim'] ?? ( isset( $_GET['data_fim'] ) ? sanitize_text_field( wp_unslash( $_GET['data_fim'] ) ) : '' );
    $busca       = $args['busca'] ?? ( isset( $_GET['busca_pedido'] ) ? sanitize_text_field( wp_unslash( $_GET['busca_pedido'] ) ) : '' );
    $filtro_area = $visao_global ? ( $args['filtro_area'] ?? ( isset( $_GET['filtro_area'] ) ? sanitize_text_field( wp_unslash( $_GET['filtro_area'] ) ) : '' ) ) : $area_restrita;
    $filtro_st   = $args['filtro_st'] ?? ( isset( $_GET['filtro_st'] ) ? sanitize_text_field( wp_unslash( $_GET['filtro_st'] ) ) : 'todos_status' );
    $filtro_fp   = $args['filtro_fp'] ?? ( isset( $_GET['filtro_fp'] ) ? sanitize_text_field( wp_unslash( $_GET['filtro_fp'] ) ) : '' );
    $paged       = max( 1, intval( $args['paged'] ?? ( $_GET['paged'] ?? 1 ) ) );
    $per_page    = intval( $args['per_page'] ?? 40 );

    $busca_num_check = ltrim( trim( $busca ), '#' );
    if ( ! empty( $busca_num_check ) && is_numeric( $busca_num_check ) && $periodo !== 'custom' && empty( $args['periodo'] ) ) {
        $periodo     = 'todos';
        $data_inicio = '';
        $data_fim    = '';
    } elseif ( ! empty( $busca ) && empty( $_GET['periodo'] ) && empty( $args['periodo'] ) ) {
        $periodo = 'todos';
    }

    $hoje = current_time( 'Y-m-d' );
    if ( $periodo === 'hoje' ) {
        $data_inicio = $hoje;
        $data_fim    = $hoje;
    } elseif ( $periodo === '7d' ) {
        $data_inicio = gmdate( 'Y-m-d', strtotime( $hoje . ' -7 days' ) );
        $data_fim    = $hoje;
    } elseif ( $periodo === '30d' ) {
        $data_inicio = gmdate( 'Y-m-d', strtotime( $hoje . ' -30 days' ) );
        $data_fim    = $hoje;
    } elseif ( $periodo === 'mes' ) {
        $data_inicio = gmdate( 'Y-m-01', strtotime( $hoje ) );
        $data_fim    = $hoje;
    } elseif ( $periodo === 'todos' ) {
        $data_inicio = '';
        $data_fim    = '';
    }

    $tabela_orders    = "{$wpdb->prefix}wc_orders";
    $tabela_ordermeta = "{$wpdb->prefix}wc_orders_meta";
    $tabela_meta      = "{$wpdb->prefix}postmeta";

    $join_sql  = "";
    $where_sql = " WHERE o.type = 'shop_order' ";
    $params    = array();

    // Suporte a: Antes do acerto (liberado / parcial), Depois do acerto (concluido) ou Todos
    if ( $filtro_st === 'pendentes' ) {
        $where_sql .= " AND o.status IN ('wc-liberado', 'wc-pago-aguardando-r') ";
    } elseif ( $filtro_st === 'liberado' ) {
        $where_sql .= " AND o.status = 'wc-liberado' ";
    } elseif ( $filtro_st === 'parcial' ) {
        $where_sql .= " AND o.status = 'wc-pago-aguardando-r' ";
    } elseif ( $filtro_st === 'concluido' ) {
        $where_sql .= " AND o.status = 'wc-completed' ";
    } elseif ( $filtro_st === 'cancelado_loja' ) {
        $where_sql .= " AND o.status = 'wc-cancelado-loja' ";
    } elseif ( $filtro_st === 'com_devolucao' ) {
        $where_sql .= " AND (o.status = 'wc-cancelado-loja' OR EXISTS (SELECT 1 FROM {$tabela_meta} pm_dev WHERE pm_dev.post_id = o.id AND pm_dev.meta_key = '_devolucao_pendente_estoque' AND pm_dev.meta_value = '1')) ";
    } else {
        // Padrão: Todos (Antes + Depois do Acerto + Cancelados) para o Dashboard e Tabela sempre refletirem tudo!
        $where_sql .= " AND o.status IN ('wc-liberado', 'wc-pago-aguardando-r', 'wc-completed', 'wc-cancelado-loja') ";
    }

    $col_data_chart = "o.date_created_gmt";
    if ( $tipo_data === 'fechamento' ) {
        $tabela_op = "{$wpdb->prefix}wc_order_operational_data";
        $join_sql .= " LEFT JOIN {$tabela_op} op_dt ON (o.id = op_dt.order_id) ";
        $where_sql .= " AND op_dt.date_completed_gmt IS NOT NULL ";
        if ( ! empty( $data_inicio ) ) {
            $where_sql .= " AND op_dt.date_completed_gmt >= %s ";
            $params[]   = get_gmt_from_date( $data_inicio . ' 00:00:00' );
        }
        if ( ! empty( $data_fim ) ) {
            $where_sql .= " AND op_dt.date_completed_gmt <= %s ";
            $params[]   = get_gmt_from_date( $data_fim . ' 23:59:59' );
        }
        $col_data_chart = "op_dt.date_completed_gmt";
    } elseif ( $tipo_data === 'estoque' ) {
        $join_sql .= " LEFT JOIN {$tabela_meta} pm_sep_dt ON (o.id = pm_sep_dt.post_id AND pm_sep_dt.meta_key = '_data_separacao') ";
        $where_sql .= " AND pm_sep_dt.meta_value IS NOT NULL AND pm_sep_dt.meta_value != '' ";
        if ( ! empty( $data_inicio ) ) {
            $where_sql .= " AND pm_sep_dt.meta_value >= %s ";
            $params[]   = $data_inicio . ' 00:00:00';
        }
        if ( ! empty( $data_fim ) ) {
            $where_sql .= " AND pm_sep_dt.meta_value <= %s ";
            $params[]   = $data_fim . ' 23:59:59';
        }
        $col_data_chart = "COALESCE(DATE_ADD(CAST(pm_sep_dt.meta_value AS DATETIME), INTERVAL 3 HOUR), o.date_created_gmt)";
    } else {
        if ( ! empty( $data_inicio ) ) {
            $where_sql .= " AND o.date_created_gmt >= %s ";
            $params[]   = get_gmt_from_date( $data_inicio . ' 00:00:00' );
        }
        if ( ! empty( $data_fim ) ) {
            $where_sql .= " AND o.date_created_gmt <= %s ";
            $params[]   = get_gmt_from_date( $data_fim . ' 23:59:59' );
        }
    }

    $ids_l3_sql = implode( ',', array_map( 'intval', function_exists( 'sunday_obter_ids_l3' ) ? sunday_obter_ids_l3() : array( 6, 3572 ) ) );
    if ( ! empty( $filtro_area ) ) {
        $join_sql .= " LEFT JOIN {$tabela_meta} pm_area ON (o.id = pm_area.post_id AND pm_area.meta_key = '_area_pedido') ";
        if ( $filtro_area === 'L3' ) {
            $where_sql .= " AND (pm_area.meta_value = 'L3' OR ((pm_area.meta_value IS NULL OR pm_area.meta_value = '') AND o.customer_id IN ({$ids_l3_sql}))) ";
        } elseif ( $filtro_area === 'L1' ) {
            $where_sql .= " AND (pm_area.meta_value = 'L1' OR ((pm_area.meta_value IS NULL OR pm_area.meta_value = '') AND o.customer_id NOT IN ({$ids_l3_sql}))) ";
        } else {
            $where_sql .= " AND pm_area.meta_value = %s ";
            $params[]   = $filtro_area;
        }
    }

    if ( ! empty( $busca ) ) {
        $busca_limpa = ltrim( trim( $busca ), '#' );
        if ( is_numeric( $busca_limpa ) ) {
            $ids_busca   = array( intval( $busca_limpa ) );
            $ids_por_num = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT DISTINCT order_id FROM {$tabela_ordermeta} WHERE meta_key = '_order_number' AND meta_value = %s",
                    (string) $busca_limpa
                )
            );
            if ( ! empty( $ids_por_num ) ) {
                $ids_busca = array_values( array_unique( array_merge( $ids_busca, array_map( 'intval', $ids_por_num ) ) ) );
            }
            if ( count( $ids_busca ) === 1 ) {
                $where_sql .= " AND o.id = %d ";
                $params[]   = $ids_busca[0];
            } else {
                $placeholders = implode( ',', array_fill( 0, count( $ids_busca ), '%d' ) );
                $where_sql   .= " AND o.id IN ({$placeholders}) ";
                $params       = array_merge( $params, $ids_busca );
            }
        } else {
            $tabela_addr = "{$wpdb->prefix}wc_order_addresses";
            $join_sql   .= " LEFT JOIN {$tabela_meta} pm_cli ON (o.id = pm_cli.post_id AND pm_cli.meta_key = '_cliente_manual') ";
            $join_sql   .= " LEFT JOIN {$tabela_addr} addr_b ON (o.id = addr_b.order_id AND addr_b.address_type = 'billing') ";
            $like        = '%' . $wpdb->esc_like( $busca_limpa ) . '%';
            $where_sql  .= " AND ( (pm_cli.meta_value IS NOT NULL AND pm_cli.meta_value != '' AND pm_cli.meta_value LIKE %s) OR ( (pm_cli.meta_value IS NULL OR pm_cli.meta_value = '') AND (CONCAT_WS(' ', addr_b.first_name, addr_b.last_name) LIKE %s OR o.billing_email LIKE %s) ) ) ";
            $params[]    = $like;
            $params[]    = $like;
            $params[]    = $like;
        }
    }

    if ( ! empty( $filtro_fp ) ) {
        if ( $filtro_fp === 'Depósito (Bradesco)' ) {
            $where_sql .= " AND EXISTS (SELECT 1 FROM {$tabela_meta} pm_fp WHERE pm_fp.post_id = o.id AND pm_fp.meta_key = '_transacao_pagamento' AND pm_fp.meta_value LIKE %s AND pm_fp.meta_value LIKE %s) ";
            $params[]   = '%"Depósito"%';
            $params[]   = '%"Bradesco"%';
        } elseif ( $filtro_fp === 'Depósito (Itaú)' ) {
            $where_sql .= " AND EXISTS (SELECT 1 FROM {$tabela_meta} pm_fp WHERE pm_fp.post_id = o.id AND pm_fp.meta_key = '_transacao_pagamento' AND pm_fp.meta_value LIKE %s AND pm_fp.meta_value LIKE %s) ";
            $params[]   = '%"Depósito"%';
            $params[]   = '%"Itaú"%';
        } else {
            $where_sql .= " AND EXISTS (SELECT 1 FROM {$tabela_meta} pm_fp WHERE pm_fp.post_id = o.id AND pm_fp.meta_key = '_transacao_pagamento' AND pm_fp.meta_value LIKE %s) ";
            $params[]   = '%"' . $wpdb->esc_like( $filtro_fp ) . '"%';
        }
    }

    $sql_count = "SELECT COUNT(DISTINCT o.id) FROM {$tabela_orders} o {$join_sql} {$where_sql}";
    if ( ! empty( $params ) ) {
        $total_registros = (int) $wpdb->get_var( $wpdb->prepare( $sql_count, $params ) );
    } else {
        $total_registros = (int) $wpdb->get_var( $sql_count );
    }

    if ( $per_page > 0 ) {
        $total_paginas = max( 1, (int) ceil( $total_registros / $per_page ) );
        $offset        = ( $paged - 1 ) * $per_page;
        $sql_ids       = "SELECT DISTINCT o.id FROM {$tabela_orders} o {$join_sql} {$where_sql} ORDER BY o.id DESC LIMIT %d OFFSET %d";
        $params_ids    = array_merge( $params, array( $per_page, $offset ) );
        $order_ids     = $wpdb->get_col( $wpdb->prepare( $sql_ids, $params_ids ) );
    } else {
        $total_paginas = 1;
        $sql_ids       = "SELECT DISTINCT o.id FROM {$tabela_orders} o {$join_sql} {$where_sql} ORDER BY o.id DESC";
        if ( ! empty( $params ) ) {
            $order_ids = $wpdb->get_col( $wpdb->prepare( $sql_ids, $params ) );
        } else {
            $order_ids = $wpdb->get_col( $sql_ids );
        }
    }

    // --- ANALYTICS ULTRA-RÁPIDO (SQL AGREGADO PARA KPIs E GRÁFICOS) ---
    $analytics = array(
        'total_valor'        => 0.0,
        'total_recebido'     => 0.0,
        'total_trocas'       => 0.0,
        'total_descontos'       => 0.0,
        'total_mercadoria_loja' => 0.0,
        'total_frete_apartado'  => 0.0,
        'total_pendente'        => 0.0,
        'qtd_concluidos'     => 0,
        'qtd_pendentes'      => 0,
        'por_dia'            => array(),
        'por_area'           => array(),
        'por_modalidade'     => array(
            'Dinheiro'            => 0.0,
            'Crédito'             => 0.0,
            'Débito'              => 0.0,
            'Pix'                 => 0.0,
            'Boleto'              => 0.0,
            'Depósito (Bradesco)' => 0.0,
            'Depósito (Itaú)'     => 0.0,
            'Cheque'              => 0.0,
            'Troca de Mercadoria' => 0.0,
        ),
    );

    if ( ! empty( $args['incluir_analytics'] ) ) {
        // Materializa pedidos únicos filtrados 1 única vez em TEMPORARY TABLE na sessão MySQL (P1-2),
        // evitando reexecutar JOINs pesados em iot_postmeta 6 vezes no bloco de analytics.
        $sub_orders_flt = "SELECT DISTINCT o.id, o.status, o.total_amount, {$col_data_chart} AS date_created_gmt, o.customer_id
                           FROM {$tabela_orders} o {$join_sql} {$where_sql}";

        $tmp_tbl   = 'tmp_sunday_flt_' . wp_rand( 100000, 999999 );
        $tmp_criou = false;
        $wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$tmp_tbl}" );
        $sql_tmp_create = "CREATE TEMPORARY TABLE {$tmp_tbl} (
            id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            status VARCHAR(30) NOT NULL,
            total_amount DECIMAL(26,8) NOT NULL DEFAULT 0,
            date_created_gmt DATETIME NULL,
            customer_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            KEY idx_status (status)
        ) ENGINE=InnoDB";
        if ( $wpdb->query( $sql_tmp_create ) !== false ) {
            $sql_insert_tmp = "INSERT IGNORE INTO {$tmp_tbl} (id, status, total_amount, date_created_gmt, customer_id) {$sub_orders_flt}";
            $ins_res        = ! empty( $params ) ? $wpdb->query( $wpdb->prepare( $sql_insert_tmp, $params ) ) : $wpdb->query( $sql_insert_tmp );
            if ( $ins_res !== false ) {
                $tmp_criou = true;
            } else {
                $wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$tmp_tbl}" );
            }
        }

        $fonte_orders     = $tmp_criou ? $tmp_tbl : "({$sub_orders_flt})";
        $params_analytics = $tmp_criou ? array() : $params;

        try {
            // 1. Totais por dia e status (em 1 query SQL sobre pedidos únicos)
            $sql_dia  = "SELECT DATE(DATE_SUB(o_flt.date_created_gmt, INTERVAL 3 HOUR)) AS dia, o_flt.status, COUNT(*) AS qtd, SUM(ROUND(o_flt.total_amount, 2)) AS soma
                         FROM {$fonte_orders} o_flt
                         GROUP BY dia, o_flt.status ORDER BY dia ASC";
            $rows_dia = ! empty( $params_analytics ) ? $wpdb->get_results( $wpdb->prepare( $sql_dia, $params_analytics ) ) : $wpdb->get_results( $sql_dia );

            foreach ( (array) $rows_dia as $r ) {
                if ( $r->status === 'wc-cancelado-loja' ) {
                    continue;
                }
                $dia   = $r->dia ?: 'Sem data';
                $soma  = (float) $r->soma;
                $qtd   = (int) $r->qtd;
                $analytics['total_valor'] += $soma;
                if ( $r->status === 'wc-completed' ) {
                    $analytics['qtd_concluidos'] += $qtd;
                } else {
                    $analytics['qtd_pendentes'] += $qtd;
                }
                if ( ! isset( $analytics['por_dia'][ $dia ] ) ) {
                    $analytics['por_dia'][ $dia ] = array( 'total' => 0.0, 'concluido' => 0.0, 'pendente' => 0.0, 'qtd' => 0 );
                }
                $analytics['por_dia'][ $dia ]['total'] += $soma;
                $analytics['por_dia'][ $dia ]['qtd']   += $qtd;
                if ( $r->status === 'wc-completed' ) {
                    $analytics['por_dia'][ $dia ]['concluido'] += $soma;
                } else {
                    $analytics['por_dia'][ $dia ]['pendente'] += $soma;
                }
            }

            // 2. Totais por Área (Loja 1, Loja 3, L2) — alinha fallback de customer_id com o filtro e exclui cancelados pela loja
            $sql_area  = "SELECT CASE
                                     WHEN NULLIF(area_raw, '') IS NOT NULL THEN area_raw
                                     WHEN o_flt.customer_id IN ({$ids_l3_sql}) THEN 'L3'
                                     ELSE 'L1'
                                 END AS area_lbl,
                                 COUNT(*) AS qtd,
                                 SUM(ROUND(o_flt.total_amount, 2)) AS soma
                          FROM (
                              SELECT o_base.id, o_base.total_amount, o_base.customer_id,
                                     (SELECT pm_a.meta_value
                                      FROM {$tabela_meta} pm_a
                                      WHERE pm_a.post_id = o_base.id AND pm_a.meta_key = '_area_pedido'
                                      ORDER BY pm_a.meta_id DESC LIMIT 1) AS area_raw
                              FROM {$fonte_orders} o_base
                              WHERE o_base.status != 'wc-cancelado-loja'
                          ) o_flt
                          GROUP BY area_lbl ORDER BY soma DESC";
            $rows_area = ! empty( $params_analytics ) ? $wpdb->get_results( $wpdb->prepare( $sql_area, $params_analytics ) ) : $wpdb->get_results( $sql_area );
            foreach ( (array) $rows_area as $ra ) {
                $analytics['por_area'][ $ra->area_lbl ] = array( 'total' => (float) $ra->soma, 'qtd' => (int) $ra->qtd );
            }

            // 3. Pagamentos registrados (_transacao_pagamento) no período + abatimento limitado por pedido em aberto (P2-4)
            $sql_pg  = "SELECT o_flt.id, o_flt.status, o_flt.total_amount, pm_pg.meta_value
                        FROM {$fonte_orders} o_flt
                        INNER JOIN {$tabela_meta} pm_pg ON (o_flt.id = pm_pg.post_id AND pm_pg.meta_key = '_transacao_pagamento')
                        WHERE o_flt.status != 'wc-cancelado-loja'";
            $rows_pg = ! empty( $params_analytics ) ? $wpdb->get_results( $wpdb->prepare( $sql_pg, $params_analytics ) ) : $wpdb->get_results( $sql_pg );
            $abertos_totais = array();
            $abertos_pagos  = array();
            foreach ( (array) $rows_pg as $row_pg ) {
                $pg = maybe_unserialize( $row_pg->meta_value );
                if ( is_array( $pg ) && ! empty( $pg['valor'] ) ) {
                    $val_pg   = (float) $pg['valor'];
                    $forma_pg = $pg['forma_pagamento'] ?? '';
                    if ( $forma_pg === 'Troca de Mercadoria' ) {
                        $analytics['total_trocas'] += $val_pg;
                        $analytics['por_modalidade']['Troca de Mercadoria'] = ( $analytics['por_modalidade']['Troca de Mercadoria'] ?? 0.0 ) + $val_pg;
                    } else {
                        $analytics['total_recebido'] += $val_pg;
                        if ( $forma_pg === 'Depósito' ) {
                            $chave = ( ( $pg['instituicao'] ?? '' ) === 'Itaú' ) ? 'Depósito (Itaú)' : 'Depósito (Bradesco)';
                            $analytics['por_modalidade'][ $chave ] = ( $analytics['por_modalidade'][ $chave ] ?? 0.0 ) + $val_pg;
                        } elseif ( isset( $analytics['por_modalidade'][ $forma_pg ] ) ) {
                            $analytics['por_modalidade'][ $forma_pg ] += $val_pg;
                        } elseif ( $val_pg > 0 ) {
                            $analytics['por_modalidade']['Outros'] = ( $analytics['por_modalidade']['Outros'] ?? 0.0 ) + $val_pg;
                        }
                    }
                    if ( $row_pg->status === 'wc-liberado' || $row_pg->status === 'wc-pago-aguardando-r' ) {
                        $pid_pg = (int) $row_pg->id;
                        $abertos_totais[ $pid_pg ] = round( (float) $row_pg->total_amount, 2 );
                        $abertos_pagos[ $pid_pg ]  = ( $abertos_pagos[ $pid_pg ] ?? 0.0 ) + $val_pg;
                    }
                }
            }
            $pago_em_abertos = 0.0;
            foreach ( $abertos_pagos as $pid_pg => $pg_ped ) {
                $pago_em_abertos += min( $pg_ped, $abertos_totais[ $pid_pg ] );
            }

            // 4. Descontos aplicados (fees negativas) no período — exclui cancelados pela loja
            $tabela_items    = "{$wpdb->prefix}woocommerce_order_items";
            $tabela_itemmeta = "{$wpdb->prefix}woocommerce_order_itemmeta";
            $sql_desc  = "SELECT SUM(ABS(CAST(im.meta_value AS DECIMAL(12,2))))
                          FROM {$fonte_orders} o_flt
                          INNER JOIN {$tabela_items} oi ON (o_flt.id = oi.order_id AND oi.order_item_type = 'fee' AND oi.order_item_name NOT LIKE 'Devolu%')
                          INNER JOIN {$tabela_itemmeta} im ON (oi.order_item_id = im.order_item_id AND im.meta_key = '_line_total' AND CAST(im.meta_value AS DECIMAL(12,2)) < 0)
                          WHERE o_flt.status != 'wc-cancelado-loja'";
            $soma_desc = ! empty( $params_analytics ) ? $wpdb->get_var( $wpdb->prepare( $sql_desc, $params_analytics ) ) : $wpdb->get_var( $sql_desc );
            $analytics['total_descontos'] = (float) $soma_desc;

            // 5. Total de Mercadoria Retirada Direto da Loja no período — exclui cancelados pela loja
            $sql_mloja  = "SELECT SUM(CAST(COALESCE((
                               SELECT pm_ml.meta_value
                               FROM {$tabela_meta} pm_ml
                               WHERE pm_ml.post_id = o_flt.id AND pm_ml.meta_key = '_valor_mercadoria_loja'
                               ORDER BY pm_ml.meta_id DESC LIMIT 1
                           ), 0) AS DECIMAL(12,2)))
                           FROM {$fonte_orders} o_flt
                           WHERE o_flt.status != 'wc-cancelado-loja'";
            $soma_mloja = ! empty( $params_analytics ) ? $wpdb->get_var( $wpdb->prepare( $sql_mloja, $params_analytics ) ) : $wpdb->get_var( $sql_mloja );
            $analytics['total_mercadoria_loja'] = (float) $soma_mloja;

            // 5b. Total de Fretes à Parte (informativos, fora da baixa do pedido) no período
            $sql_frete_ap  = "SELECT SUM(CAST(COALESCE((
                                  SELECT pm_fa.meta_value
                                  FROM {$tabela_meta} pm_fa
                                  WHERE pm_fa.post_id = o_flt.id AND pm_fa.meta_key = '_frete_apartado_sunday'
                                  ORDER BY pm_fa.meta_id DESC LIMIT 1
                              ), 0) AS DECIMAL(12,2)))
                              FROM {$fonte_orders} o_flt
                              WHERE o_flt.status != 'wc-cancelado-loja'";
            $soma_frete_ap = ! empty( $params_analytics ) ? $wpdb->get_var( $wpdb->prepare( $sql_frete_ap, $params_analytics ) ) : $wpdb->get_var( $sql_frete_ap );
            $analytics['total_frete_apartado'] = (float) $soma_frete_ap;

            // Calcula Saldo Pendente considerando apenas pedidos ainda em aberto (liberado / parcial) MENOS o que já foi pago parcialmente neles
            $soma_abertos = 0.0;
            foreach ( $analytics['por_dia'] as $d_info ) {
                $soma_abertos += (float) $d_info['pendente'];
            }
            $analytics['total_pendente'] = max( 0.0, $soma_abertos - $pago_em_abertos );
        } finally {
            if ( $tmp_criou ) {
                $wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$tmp_tbl}" );
            }
        }
    }

    return array(
        'order_ids'       => is_array( $order_ids ) ? $order_ids : array(),
        'total_registros' => $total_registros,
        'total_paginas'   => $total_paginas,
        'paged'           => $paged,
        'periodo'         => $periodo,
        'tipo_data'       => $tipo_data,
        'data_inicio'     => $data_inicio,
        'data_fim'        => $data_fim,
        'busca'           => $busca,
        'filtro_area'     => $filtro_area,
        'filtro_st'       => $filtro_st,
        'filtro_fp'       => $filtro_fp,
        'visao_global'    => $visao_global,
        'analytics'       => $analytics,
    );
}

/**
 * 12. Intercepta a Exportação para Excel (.CSV) ou Relatório PDF / Impressão antes dos headers do WordPress.
 */
add_action( 'admin_init', function() {
    // Visualizador autenticado de comprovantes/extratos privados (respeita isolamento L1/L3/Admin)
    if ( isset( $_GET['page'] ) && $_GET['page'] === 'financeiro-loja' && ! empty( $_GET['sunday_ver_comprovante'] ) ) {
        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            wp_die( 'Acesso negado.' );
        }
        $pid_c = intval( $_GET['pedido_id'] ?? 0 );
        $cid   = sanitize_text_field( wp_unslash( $_GET['cid'] ?? '' ) );
        check_admin_referer( 'sunday_ver_comp_' . $pid_c );

        $order_c = wc_get_order( $pid_c );
        if ( ! $order_c || ! verificar_permissao_visualizacao_pedido_diaadia( $order_c, wp_get_current_user() ) ) {
            wp_die( '🔒 Bloqueio de Segurança: Sem permissão para visualizar comprovante deste pedido.', 'Acesso Negado', array( 'response' => 403 ) );
        }

        $comps = sunday_listar_comprovantes_pedido( $pid_c );
        $alvo  = null;
        foreach ( $comps as $c ) {
            if ( ( $c['id'] ?? '' ) === $cid ) {
                $alvo = $c;
                break;
            }
        }
        if ( ! $alvo || empty( $alvo['arquivo'] ) ) {
            wp_die( 'Comprovante não encontrado.', 'Não Encontrado', array( 'response' => 404 ) );
        }

        $base_real = realpath( sunday_diretorio_comprovantes_base() );
        $file_real = realpath( sunday_diretorio_comprovantes_base() . '/' . ltrim( $alvo['arquivo'], '/' ) );
        if ( ! $base_real || ! $file_real || strpos( $file_real, $base_real ) !== 0 || ! is_file( $file_real ) ) {
            wp_die( 'Arquivo indisponível.', 'Não Encontrado', array( 'response' => 404 ) );
        }

        $mime = $alvo['mime'] ?: 'application/octet-stream';
        $nome = sanitize_file_name( $alvo['nome_orig'] ?: basename( $file_real ) );
        header( 'Content-Type: ' . $mime );
        header( 'Content-Disposition: inline; filename="' . $nome . '"' );
        header( 'Content-Length: ' . filesize( $file_real ) );
        header( 'X-Content-Type-Options: nosniff' );
        header( 'Cache-Control: private, max-age=3600' );
        readfile( $file_real );
        exit;
    }

    // Ação rápida para Estoque/Admin confirmar que recebeu a peça devolvida de volta na prateleira
    if ( isset( $_GET['page'] ) && $_GET['page'] === 'financeiro-loja' && ! empty( $_GET['confirmar_retorno_estoque'] ) ) {
        if ( ! sunday_usuario_tem_visao_global_financeiro() ) {
            wp_die( 'Apenas Estoque ou Administração pode confirmar o retorno físico ao estoque.' );
        }
        $oid_ret = intval( $_GET['confirmar_retorno_estoque'] );
        check_admin_referer( 'sunday_retorno_estoque_' . $oid_ret );
        $order_ret    = wc_get_order( $oid_ret );
        $tipo_retorno = '1';
        $num_ret_qs   = (string) $oid_ret;
        if ( $order_ret ) {
            $u_ret        = wp_get_current_user();
            $num_ret_qs   = (string) $order_ret->get_order_number();
            $GLOBALS['sunday_processando_retorno_estoque'] = true;
            $is_cancel_st = ( $order_ret->get_status() === 'cancelado-loja' );
            $tipo_retorno = $is_cancel_st ? 'cancelado' : 'parcial';

            update_post_meta( $oid_ret, '_devolucao_pendente_estoque', 'conferido' );
            $order_ret->update_meta_data( '_devolucao_pendente_estoque', 'conferido' );

            $nota_partes = array(
                sprintf( '✅ CONFERÊNCIA DE ESTOQUE: Retorno físico da(s) peça(s) confirmado por %s (%s).', $u_ret->display_name, $u_ret->user_login )
            );

            // Se o pedido foi cancelado no balcão e teve estoque baixado na separação, restaura os níveis nativamente
            if ( $is_cancel_st ) {
                $stock_reduced = false;
                $ds = $order_ret->get_data_store();
                if ( $ds && method_exists( $ds, 'get_stock_reduced' ) ) {
                    $stock_reduced = (bool) $ds->get_stock_reduced( $order_ret->get_id() );
                } else {
                    $stock_reduced = ( 'yes' === get_post_meta( $order_ret->get_id(), '_order_stock_reduced', true ) );
                }

                if ( $stock_reduced && function_exists( 'wc_maybe_increase_stock_levels' ) ) {
                    wc_maybe_increase_stock_levels( $order_ret );
                    $itens_restaurados = array();
                    foreach ( $order_ret->get_items() as $item ) {
                        $p_obj = $item->get_product();
                        $nome_p = $p_obj ? $p_obj->get_name() : $item->get_name();
                        $itens_restaurados[] = $item->get_quantity() . 'x ' . $nome_p;
                    }
                    if ( ! empty( $itens_restaurados ) ) {
                        $nota_partes[] = '📦 ESTOQUE RESTAURADO NO SISTEMA: ' . implode( ', ', $itens_restaurados ) . '.';
                    } else {
                        $nota_partes[] = '📦 Níveis de estoque restaurados no sistema com sucesso.';
                    }
                }
            } else {
                $nota_partes[] = '⚠️ DEVOLUÇÃO PARCIAL: o saldo de SKU no WooCommerce NÃO é reposto automaticamente. Ajuste manualmente a quantidade dos itens devolvidos no cadastro dos produtos.';
            }

            $order_ret->add_order_note( implode( "\n", $nota_partes ) );
            $order_ret->save();
        }
        wp_safe_redirect( remove_query_arg( array( 'confirmar_retorno_estoque', '_wpnonce' ), add_query_arg( array( 'retorno_ok' => $tipo_retorno, 'pedido_ret_est' => $num_ret_qs ) ) ) );
        exit;
    }

    // Ação rápida para Estoque/Admin confirmar que recebeu a peça da Troca de Mercadoria no galpão
    if ( isset( $_GET['page'] ) && $_GET['page'] === 'financeiro-loja' && ! empty( $_GET['confirmar_retorno_troca'] ) ) {
        if ( ! sunday_usuario_tem_visao_global_financeiro() ) {
            wp_die( 'Apenas Estoque ou Administração pode confirmar o recebimento físico da troca no estoque.' );
        }
        $oid_tr = intval( $_GET['confirmar_retorno_troca'] );
        check_admin_referer( 'sunday_retorno_troca_' . $oid_tr );
        $order_tr  = wc_get_order( $oid_tr );
        $num_tr_qs = (string) $oid_tr;
        if ( $order_tr ) {
            $GLOBALS['sunday_processando_retorno_estoque'] = true;
            $u_tr      = wp_get_current_user();
            $num_tr_qs = (string) $order_tr->get_order_number();
            update_post_meta( $oid_tr, '_troca_pendente_estoque', 'conferido' );
            $order_tr->update_meta_data( '_troca_pendente_estoque', 'conferido' );
            $order_tr->add_order_note( sprintf( '✅ CONFERÊNCIA DE ESTOQUE (TROCA): Peça(s) da troca recebida(s) fisicamente por %s (%s).', $u_tr->display_name, $u_tr->user_login ) );
            $order_tr->save();
        }
        wp_safe_redirect( remove_query_arg( array( 'confirmar_retorno_troca', '_wpnonce' ), add_query_arg( array( 'retorno_ok' => 'troca', 'pedido_ret_est' => $num_tr_qs ) ) ) );
        exit;
    }

    // Ação auditada: editar apenas o campo Nome do Cliente (Manual) em pedidos em aberto (sem destravar WooCommerce)
    if ( isset( $_POST['sunday_editar_cliente_manual'] ) && $_POST['sunday_editar_cliente_manual'] === '1' ) {
        if ( ! is_user_logged_in() || ! current_user_can( 'edit_shop_orders' ) ) {
            wp_die( '🔒 Bloqueio de Segurança: Acesso negado.', 'Acesso Negado', array( 'response' => 403 ) );
        }
        check_admin_referer( 'sunday_editar_cliente_manual_action', 'sunday_editar_cliente_nonce' );

        $pid_ce    = intval( $_POST['cliente_manual_pedido_id'] ?? 0 );
        $pedido_ce = wc_get_order( $pid_ce );
        $user_ce   = wp_get_current_user();

        if ( ! $pedido_ce || ! sunday_pode_editar_cliente_manual( $pedido_ce, $user_ce ) ) {
            wp_die( '🔒 Bloqueio de Segurança: Você não tem permissão para alterar o nome do cliente deste pedido (verifique loja e status em aberto).', 'Acesso Negado', array( 'response' => 403, 'back_link' => true ) );
        }

        $novo_nome_ce = isset( $_POST['novo_cliente_manual'] ) ? wp_unslash( $_POST['novo_cliente_manual'] ) : '';
        $res_ce       = sunday_atualizar_cliente_manual_pedido( $pedido_ce, $novo_nome_ce, $user_ce );
        if ( empty( $res_ce['ok'] ) ) {
            wp_die( esc_html( $res_ce['error'] ), 'Dados Inválidos', array( 'response' => 400, 'back_link' => true ) );
        }

        $redirect_ce = remove_query_arg(
            array( 'acerto', 'pedidos_ok', 'cancelado_ok', 'retorno_ok', 'pedido_ret_est', 'retificado_ok', 'pedido_ret', 'sunday_export' ),
            add_query_arg( array( 'cliente_editado_ok' => '1', 'pedido_ce' => '#' . $pedido_ce->get_order_number() ) )
        );
        wp_safe_redirect( $redirect_ce );
        exit;
    }
    if ( ! isset( $_GET['page'] ) || $_GET['page'] !== 'financeiro-loja' || empty( $_GET['sunday_export'] ) ) {
        return;
    }
    if ( ! current_user_can( 'edit_shop_orders' ) ) {
        wp_die( 'Acesso negado.' );
    }

    $tipo_export = sanitize_text_field( wp_unslash( $_GET['sunday_export'] ) );

    // Helper para sanitizar células do CSV contra CSV Formula Injection (P1-3)
    $sanitizar_csv = function( $v ) {
        if ( is_string( $v ) && strlen( $v ) > 0 ) {
            $primeiro = substr( $v, 0, 1 );
            if ( in_array( $primeiro, array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
                return "'" . $v;
            }
        }
        return $v;
    };

    // --- EXPORTAÇÃO 1: EXCEL (.CSV VIA STREAMING EM CHUNKS SEM LIMITE) (P1-2 & P1-3) ---
    if ( $tipo_export === 'csv' ) {
        $filename = 'relatorio-financeiro-sunday-' . gmdate( 'Y-m-d-His' ) . '.csv';
        header( 'Content-Type: text/csv; charset=UTF-8' );
        header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
        header( 'Pragma: no-cache' );
        header( 'Expires: 0' );

        $out = fopen( 'php://output', 'w' );
        // BOM UTF-8 para o Microsoft Excel abrir acentos e R$ perfeitamente
        fwrite( $out, "\xEF\xBB\xBF" );

        // Pega analytics gerais do período filtrado
        $consulta_base = sunday_consultar_pedidos_financeiro_filtrados( array( 'incluir_analytics' => true, 'per_page' => 1, 'paged' => 1 ) );
        $periodo_label = ( ! empty( $consulta_base['data_inicio'] ) && ! empty( $consulta_base['data_fim'] ) )
            ? date_i18n( 'd/m/Y', strtotime( $consulta_base['data_inicio'] ) ) . ' a ' . date_i18n( 'd/m/Y', strtotime( $consulta_base['data_fim'] ) )
            : 'Histórico Completo';
        $area_label = ! empty( $consulta_base['filtro_area'] ) ? $consulta_base['filtro_area'] : 'Todas as Lojas';

        fputcsv( $out, array( 'RELATÓRIO FINANCEIRO - SUNDAY ACESSÓRIOS' ), ';' );
        fputcsv( $out, array( 'Período:', $periodo_label, 'Loja / Área:', $area_label, 'Total Encontrado:', $consulta_base['total_registros'] . ' pedido(s)', 'Gerado em:', current_time( 'd/m/Y H:i' ) ), ';' );
        fputcsv( $out, array(), ';' );

        // Cabeçalho das colunas
        fputcsv( $out, array(
            'Nº Pedido',
            'Data do Pedido',
            'Cliente',
            'Loja / Área',
            'Situação',
            'Origem da Mercadoria',
            'Mercadoria da Loja (R$)',
            'Valor Total Pedido (R$)',
            'Desconto Aplicado (R$)',
            'Troca de Mercadoria (R$)',
            'Descrição da Troca',
            'Valor Já Pago Caixa (R$)',
            'Saldo a Receber (R$)',
            'Formas de Pagamento Registradas'
        ), ';' );

        $paged_csv           = 1;
        $chunk_size          = 500;
        $cont_total_csv      = 0;
        $soma_valor_pedidos  = 0.0;
        $soma_descontos      = 0.0;
        $soma_merc_loja      = 0.0;
        $soma_trocas         = 0.0;
        $soma_ja_pago        = 0.0;
        $soma_saldo_receber  = 0.0;
        $totais_modalidades  = array(
            'Dinheiro'            => 0.0,
            'Crédito'             => 0.0,
            'Débito'              => 0.0,
            'Pix'                 => 0.0,
            'Boleto'              => 0.0,
            'Depósito (Bradesco)' => 0.0,
            'Depósito (Itaú)'     => 0.0,
            'Cheque'              => 0.0,
            'Troca de Mercadoria' => 0.0,
        );

        while ( true ) {
            $chunk_res = sunday_consultar_pedidos_financeiro_filtrados( array( 'per_page' => $chunk_size, 'paged' => $paged_csv, 'incluir_analytics' => false ) );
            $order_ids = $chunk_res['order_ids'];
            if ( empty( $order_ids ) ) {
                break;
            }
            update_meta_cache( 'post', array_map( 'intval', $order_ids ) );

            foreach ( $order_ids as $p_id ) {
                $pedido = wc_get_order( (int) $p_id );
                if ( ! $pedido ) {
                    continue;
                }

                $cont_total_csv++;
                $p_total        = round( (float) $pedido->get_total(), 2 );
                $p_pagos        = listar_pagamentos_de_pedido_diaadia( $p_id );
                $p_ja_pago      = array_sum( array_map( function( $p ) { return isset( $p['valor'] ) ? floatval( $p['valor'] ) : 0; }, $p_pagos ) );
                $status_slug    = $pedido->get_status();
                $is_cancelado   = ( $status_slug === 'cancelado-loja' || $status_slug === 'cancelled' );
                $is_concluido   = ( $status_slug === 'completed' );

                if ( $is_cancelado || $is_concluido ) {
                    $p_saldo = 0.0;
                } else {
                    $p_saldo = max( 0.0, round( $p_total - $p_ja_pago, 2 ) );
                }

                $p_desconto     = sunday_obter_total_desconto_acerto( $pedido );
                $p_merc_loja    = sunday_obter_valor_mercadoria_loja( $p_id );
                $p_origem       = get_post_meta( $p_id, '_origem_venda', true ) === 'loja_direta' ? 'Venda Direta Loja' : ( $p_merc_loja > 0 ? 'Estoque + Loja' : 'Estoque Central' );

                if ( $status_slug === 'completed' ) {
                    $status_nome = 'Concluído (Acertado)';
                } elseif ( $status_slug === 'pago-aguardando-r' ) {
                    $status_nome = 'Pago parcialmente';
                } elseif ( $status_slug === 'cancelado-loja' ) {
                    $status_nome = 'Cancelado pela Loja';
                } else {
                    $status_nome = 'Pedido pronto (Aberto)';
                }

                $cliente_manual = get_post_meta( $p_id, '_cliente_manual', true );
                $cliente_nome   = $cliente_manual ?: $pedido->get_formatted_billing_full_name();
                $area_nome      = get_post_meta( $p_id, '_area_pedido', true );
                if ( empty( $area_nome ) ) {
                    $area_nome = function_exists( 'sunday_inferir_area_pedido' ) ? sunday_inferir_area_pedido( $pedido ) : '—';
                }
                $data_criacao   = $pedido->get_date_created() ? $pedido->get_date_created()->format( 'd/m/Y H:i' ) : '';
                $resumo_pg      = sunday_obter_texto_resumo_pagamentos( $p_id );
                $p_troca        = 0.0;
                foreach ( $p_pagos as $pg_tr ) {
                    if ( ( $pg_tr['forma_pagamento'] ?? '' ) === 'Troca de Mercadoria' ) {
                        $p_troca += (float) ( $pg_tr['valor'] ?? 0 );
                    }
                }
                $p_ja_pago_caixa = max( 0.0, $p_ja_pago - $p_troca );
                $p_motivo_troca  = (string) get_post_meta( $p_id, '_motivo_troca_mercadoria', true );

                if ( $status_slug !== 'cancelado-loja' ) {
                    $soma_valor_pedidos += $p_total;
                    $soma_descontos     += $p_desconto;
                    $soma_merc_loja     += $p_merc_loja;
                    $soma_trocas        += $p_troca;
                    $soma_ja_pago       += $p_ja_pago_caixa;
                    $soma_saldo_receber += $p_saldo;

                    foreach ( $p_pagos as $pg_item ) {
                        $forma_pg = $pg_item['forma_pagamento'] ?? '';
                        $val_pg   = (float) ( $pg_item['valor'] ?? 0 );
                        if ( $forma_pg === 'Depósito' ) {
                            $chave = ( ( $pg_item['instituicao'] ?? '' ) === 'Itaú' ) ? 'Depósito (Itaú)' : 'Depósito (Bradesco)';
                            $totais_modalidades[ $chave ] = ( $totais_modalidades[ $chave ] ?? 0.0 ) + $val_pg;
                        } elseif ( isset( $totais_modalidades[ $forma_pg ] ) ) {
                            $totais_modalidades[ $forma_pg ] += $val_pg;
                        } elseif ( $val_pg > 0 ) {
                            $totais_modalidades['Outros'] = ( $totais_modalidades['Outros'] ?? 0.0 ) + $val_pg;
                        }
                    }
                }

                fputcsv( $out, array(
                    $sanitizar_csv( '#' . $pedido->get_order_number() ),
                    $sanitizar_csv( $data_criacao ),
                    $sanitizar_csv( $cliente_nome ),
                    $sanitizar_csv( $area_nome ),
                    $sanitizar_csv( $status_nome ),
                    $sanitizar_csv( $p_origem ),
                    number_format( $p_merc_loja, 2, ',', '.' ),
                    number_format( $p_total, 2, ',', '.' ),
                    number_format( $p_desconto, 2, ',', '.' ),
                    number_format( $p_troca, 2, ',', '.' ),
                    $sanitizar_csv( $p_motivo_troca ),
                    number_format( $p_ja_pago_caixa, 2, ',', '.' ),
                    number_format( $p_saldo, 2, ',', '.' ),
                    $sanitizar_csv( $resumo_pg ),
                ), ';' );
            }

            if ( ob_get_level() > 0 ) {
                ob_flush();
            }
            flush();

            if ( $paged_csv >= $chunk_res['total_paginas'] ) {
                break;
            }
            $paged_csv++;
        }

        fputcsv( $out, array(), ';' );
        fputcsv( $out, array(
            'TOTAIS DO PERÍODO',
            $cont_total_csv . ' pedido(s) exportado(s)',
            '',
            '',
            '',
            '',
            number_format( $soma_merc_loja, 2, ',', '.' ),
            number_format( $soma_valor_pedidos, 2, ',', '.' ),
            number_format( $soma_descontos, 2, ',', '.' ),
            number_format( $soma_trocas, 2, ',', '.' ),
            '',
            number_format( $soma_ja_pago, 2, ',', '.' ),
            number_format( $soma_saldo_receber, 2, ',', '.' ),
            ''
        ), ';' );

        fputcsv( $out, array(), ';' );
        fputcsv( $out, array( 'RESUMO POR FORMA DE PAGAMENTO RECEBIDA' ), ';' );
        foreach ( $totais_modalidades as $mod => $val_mod ) {
            fputcsv( $out, array( $mod, 'R$ ' . number_format( $val_mod, 2, ',', '.' ) ), ';' );
        }

        fclose( $out );
        exit;
    }

    // --- EXPORTAÇÃO 2: RELATÓRIO PDF / IMPRESSÃO EXECUTIVA (ATÉ 1.000 PEDIDOS COM AVISO SE HOUVER MAIS) ---
    $limite_pdf   = 1000;
    $resultado    = sunday_consultar_pedidos_financeiro_filtrados( array( 'per_page' => $limite_pdf, 'paged' => 1, 'incluir_analytics' => false ) );
    $order_ids    = $resultado['order_ids'];
    $total_encontrados = (int) $resultado['total_registros'];

    $linhas_dados         = array();
    $soma_valor_pedidos   = 0.0;
    $soma_descontos       = 0.0;
    $soma_merc_loja       = 0.0;
    $soma_trocas          = 0.0;
    $soma_ja_pago         = 0.0;
    $soma_saldo_receber   = 0.0;
    $totais_por_modalidade = array(
        'Dinheiro'            => 0.0,
        'Crédito'             => 0.0,
        'Débito'              => 0.0,
        'Pix'                 => 0.0,
        'Boleto'              => 0.0,
        'Depósito (Bradesco)' => 0.0,
        'Depósito (Itaú)'     => 0.0,
        'Cheque'              => 0.0,
        'Troca de Mercadoria' => 0.0,
    );

    if ( ! empty( $order_ids ) ) {
        update_meta_cache( 'post', array_map( 'intval', $order_ids ) );
    }
    foreach ( $order_ids as $oid ) {
        $pedido = wc_get_order( (int) $oid );
        if ( ! $pedido ) {
            continue;
        }
        $p_id           = $pedido->get_id();
        $p_total        = round( (float) $pedido->get_total(), 2 );
        $p_desconto     = sunday_obter_total_desconto_acerto( $pedido );
        $p_merc_loja    = sunday_obter_valor_mercadoria_loja( $p_id );
        $p_origem       = get_post_meta( $p_id, '_origem_venda', true ) === 'loja_direta' ? 'Venda Direta Loja' : ( $p_merc_loja > 0 ? 'Estoque + Loja' : 'Estoque Central' );
        $p_pagos        = listar_pagamentos_de_pedido_diaadia( $p_id );
        $p_ja_pago      = array_sum( array_map( function( $p ) { return isset( $p['valor'] ) ? floatval( $p['valor'] ) : 0; }, $p_pagos ) );
        $status_slug    = $pedido->get_status();

        // Se o pedido está Concluído ou Cancelado pela Loja, saldo a receber é zero
        if ( $status_slug === 'cancelado-loja' || $status_slug === 'completed' ) {
            $p_saldo = 0.0;
        } else {
            $p_saldo = max( 0.0, round( $p_total - $p_ja_pago, 2 ) );
        }

        if ( $status_slug !== 'cancelado-loja' ) {
            foreach ( $p_pagos as $pg ) {
                $forma_pg = $pg['forma_pagamento'] ?? '';
                $val_pg   = (float) ( $pg['valor'] ?? 0 );
                if ( $forma_pg === 'Depósito' ) {
                    $inst = $pg['instituicao'] ?? '';
                    $chave = ( $inst === 'Itaú' ) ? 'Depósito (Itaú)' : 'Depósito (Bradesco)';
                    $totais_por_modalidade[ $chave ] = ( $totais_por_modalidade[ $chave ] ?? 0.0 ) + $val_pg;
                } elseif ( isset( $totais_por_modalidade[ $forma_pg ] ) ) {
                    $totais_por_modalidade[ $forma_pg ] += $val_pg;
                } elseif ( $val_pg > 0 ) {
                    $totais_por_modalidade['Outros'] = ( $totais_por_modalidade['Outros'] ?? 0.0 ) + $val_pg;
                }
            }
        }

        if ( $status_slug === 'completed' ) {
            $status_nome = 'Concluído (Acertado)';
        } elseif ( $status_slug === 'pago-aguardando-r' ) {
            $status_nome = 'Pago parcialmente';
        } elseif ( $status_slug === 'cancelado-loja' ) {
            $status_nome = 'Cancelado pela Loja';
        } else {
            $status_nome = 'Pedido pronto (Aberto)';
        }

        $cliente_manual = get_post_meta( $p_id, '_cliente_manual', true );
        $cliente_nome   = $cliente_manual ?: $pedido->get_formatted_billing_full_name();
        $area_nome      = get_post_meta( $p_id, '_area_pedido', true );
        if ( empty( $area_nome ) ) {
            $area_nome = function_exists( 'sunday_inferir_area_pedido' ) ? sunday_inferir_area_pedido( $pedido ) : '—';
        }
        $data_criacao   = $pedido->get_date_created() ? $pedido->get_date_created()->format( 'd/m/Y H:i' ) : '';
        $resumo_pg      = sunday_obter_texto_resumo_pagamentos( $p_id );

        $p_troca = 0.0;
        foreach ( $p_pagos as $pg_tr ) {
            if ( ( $pg_tr['forma_pagamento'] ?? '' ) === 'Troca de Mercadoria' ) {
                $p_troca += (float) ( $pg_tr['valor'] ?? 0 );
            }
        }
        $p_ja_pago_caixa = max( 0.0, $p_ja_pago - $p_troca );
        $p_motivo_troca  = (string) get_post_meta( $p_id, '_motivo_troca_mercadoria', true );

        // Pedidos Cancelados pela Loja aparecem na lista para auditoria, mas não entram nas somas financeiras
        if ( $status_slug !== 'cancelado-loja' ) {
            $soma_valor_pedidos += $p_total;
            $soma_descontos     += $p_desconto;
            $soma_merc_loja     += $p_merc_loja;
            $soma_trocas        += $p_troca;
            $soma_ja_pago       += $p_ja_pago_caixa;
            $soma_saldo_receber += $p_saldo;
        }

        $linhas_dados[] = array(
            'numero'       => $pedido->get_order_number(),
            'data'         => $data_criacao,
            'cliente'      => $cliente_nome,
            'area'         => $area_nome,
            'status'       => $status_nome,
            'total'        => $p_total,
            'desconto'     => $p_desconto,
            'troca'        => $p_troca,
            'motivo_troca' => $p_motivo_troca,
            'merc_loja'    => $p_merc_loja,
            'origem'       => $p_origem,
            'ja_pago'      => $p_ja_pago_caixa,
            'saldo'        => $p_saldo,
            'pagamentos'   => $resumo_pg,
        );
    }

    $periodo_label = ( ! empty( $resultado['data_inicio'] ) && ! empty( $resultado['data_fim'] ) )
        ? date_i18n( 'd/m/Y', strtotime( $resultado['data_inicio'] ) ) . ' a ' . date_i18n( 'd/m/Y', strtotime( $resultado['data_fim'] ) )
        : 'Histórico Completo';
    $area_label = ! empty( $resultado['filtro_area'] ) ? $resultado['filtro_area'] : 'Todas as Lojas';

    // --- EXPORTAÇÃO 2: RELATÓRIO PDF / IMPRESSÃO EXECUTIVA ---
    if ( $tipo_export === 'pdf' ) {
        ?>
        <!DOCTYPE html>
        <html lang="pt-BR">
        <head>
            <meta charset="UTF-8">
            <title>Relatório Financeiro Sunday Acessórios — <?php echo esc_html( $periodo_label ); ?></title>
            <style>
                @page { size: A4 landscape; margin: 12mm; }
                body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; color: #0f172a; font-size: 12px; margin: 20px; background: #fff; }
                .no-print-bar { background: #0f172a; color: #fff; padding: 12px 18px; border-radius: 8px; margin-bottom: 18px; display: flex; justify-content: space-between; align-items: center; }
                .btn-print { background: #0284c7; color: #fff; border: none; padding: 8px 16px; border-radius: 6px; font-weight: 700; cursor: pointer; font-size: 13px; text-decoration: none; }
                .btn-back { background: #334155; color: #fff; border: none; padding: 8px 14px; border-radius: 6px; font-weight: 600; cursor: pointer; font-size: 12.5px; text-decoration: none; margin-right: 8px; }
                .header { border-bottom: 2px solid #0284c7; padding-bottom: 10px; margin-bottom: 14px; display: flex; justify-content: space-between; align-items: flex-end; }
                .header h1 { margin: 0; font-size: 20px; color: #0f172a; }
                .cards { display: grid; grid-template-columns: repeat(5, 1fr); gap: 10px; margin-bottom: 14px; }
                .card { border: 1px solid #cbd5e1; border-radius: 6px; padding: 10px 12px; background: #f8fafc; }
                .card strong { display: block; font-size: 10.5px; color: #475569; text-transform: uppercase; }
                .card span { font-size: 16px; font-weight: 700; color: #0f172a; }
                .modalidades-bar { background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 6px; padding: 8px 12px; margin-bottom: 14px; font-size: 11.5px; display: flex; flex-wrap: wrap; gap: 14px; }
                table { width: 100%; border-collapse: collapse; font-size: 11px; }
                th { background: #f1f5f9; color: #334155; text-align: left; padding: 7px 8px; border: 1px solid #cbd5e1; text-transform: uppercase; font-size: 10px; }
                td { padding: 6px 8px; border: 1px solid #e2e8f0; vertical-align: top; }
                tr:nth-child(even) td { background: #f8fafc; }
                .tfoot-row td { background: #e0f2fe !important; font-weight: 700; font-size: 12px; border-top: 2px solid #0284c7; }
                @media print {
                    .no-print-bar { display: none !important; }
                    body { margin: 0; }
                }
            </style>
        </head>
        <body>
            <div class="no-print-bar">
                <div>
                    <strong>📄 Visualização de Relatório PDF / Impressão</strong> — Escolha <em>"Salvar como PDF"</em> na janela de impressão do navegador.
                </div>
                <div>
                    <a href="javascript:window.close();" class="btn-back">&larr; Fechar Aba</a>
                    <button type="button" onclick="window.print();" class="btn-print">🖨️ Salvar em PDF / Imprimir Agora</button>
                </div>
            </div>

            <div class="header">
                <div>
                    <h1>Relatório Financeiro de Pedidos — Sunday Acessórios</h1>
                    <div style="color:#475569; font-size:12px; margin-top:3px;">
                        <strong>Período Filtrado:</strong> <?php echo esc_html( $periodo_label ); ?> &nbsp;|&nbsp;
                        <strong>Loja / Área:</strong> <?php echo esc_html( $area_label ); ?> &nbsp;|&nbsp;
                        <strong>Total de Pedidos:</strong> <?php echo count( $linhas_dados ); ?><?php if ( $total_encontrados > $limite_pdf ) : ?> <span style="color:#b45309; font-weight:700;">(de <?php echo number_format_i18n( $total_encontrados ); ?> encontrados)</span><?php endif; ?>
                    </div>
                </div>
                <div style="text-align:right; font-size:11px; color:#64748b;">
                    Emitido em: <strong><?php echo esc_html( current_time( 'd/m/Y H:i' ) ); ?></strong><br>
                    Operador: <?php echo esc_html( wp_get_current_user()->display_name ); ?>
                </div>
            </div>

            <?php if ( $total_encontrados > $limite_pdf ) : ?>
            <div style="background:#fef3c7; border:1px solid #f59e0b; padding:10px 14px; border-radius:6px; margin-bottom:14px; font-size:11.5px; color:#92400e; display:flex; align-items:center; gap:8px;">
                <span style="font-size:16px;">⚠️</span>
                <div>
                    <strong>Atenção Gerencial:</strong> Este relatório PDF exibe os primeiros <?php echo number_format_i18n( count( $linhas_dados ) ); ?> pedidos mais recentes de um total de <?php echo number_format_i18n( $total_encontrados ); ?> encontrados no período. Para a listagem analítica completa sem limite, utilize a exportação <strong>Exportar Excel (.CSV)</strong>.
                </div>
            </div>
            <?php endif; ?>

            <?php
            $pdf_truncado = ( $total_encontrados > $limite_pdf );
            $tag_amostra  = $pdf_truncado ? ' <span style="color:#b45309; font-weight:700;">(Amostra: ' . number_format_i18n( count( $linhas_dados ) ) . ' recentes)</span>' : '';
            ?>
            <?php if ( $pdf_truncado ) : ?>
            <div style="font-size:11px; color:#b45309; font-weight:700; margin-bottom:6px;">
                📌 Os totais dos cards e do resumo abaixo referem-se exclusivamente à amostra de <?php echo number_format_i18n( count( $linhas_dados ) ); ?> pedidos exibidos neste PDF (de <?php echo number_format_i18n( $total_encontrados ); ?> no filtro).
            </div>
            <?php endif; ?>
            <div class="cards">
                <div class="card">
                    <strong>Valor Total<?php echo $tag_amostra; ?></strong>
                    <span>R$ <?php echo number_format( $soma_valor_pedidos, 2, ',', '.' ); ?></span>
                </div>
                <div class="card">
                    <strong>Descontos<?php echo $tag_amostra; ?></strong>
                    <span style="color:#b45309;">R$ <?php echo number_format( $soma_descontos, 2, ',', '.' ); ?></span>
                </div>
                <div class="card">
                    <strong>Trocas<?php echo $tag_amostra; ?></strong>
                    <span style="color:#0369a1;">R$ <?php echo number_format( $soma_trocas, 2, ',', '.' ); ?></span>
                </div>
                <div class="card">
                    <strong>Recebido (Caixa)<?php echo $tag_amostra; ?></strong>
                    <span style="color:#15803d;">R$ <?php echo number_format( $soma_ja_pago, 2, ',', '.' ); ?></span>
                </div>
                <div class="card">
                    <strong>Saldo Pendente<?php echo $tag_amostra; ?></strong>
                    <span style="color:#b91c1c;">R$ <?php echo number_format( $soma_saldo_receber, 2, ',', '.' ); ?></span>
                </div>
            </div>

            <div class="modalidades-bar">
                <strong>💠 Entradas por Forma de Pagamento<?php echo $pdf_truncado ? ' (Amostra PDF)' : ' no Período'; ?>:</strong>
                <?php foreach ( $totais_por_modalidade as $mod => $val_mod ) : ?>
                    <span><strong><?php echo esc_html( $mod ); ?>:</strong> R$ <?php echo number_format( $val_mod, 2, ',', '.' ); ?></span>
                <?php endforeach; ?>
            </div>

            <table>
                <thead>
                    <tr>
                        <th>Nº Pedido</th>
                        <th>Data / Hora</th>
                        <th>Cliente</th>
                        <th>Loja</th>
                        <th>Situação</th>
                        <th>Origem</th>
                        <th>Merc. Loja</th>
                        <th>Valor Pedido</th>
                        <th>Desconto</th>
                        <th>Troca</th>
                        <th>Já Pago (Caixa)</th>
                        <th>Saldo a Receber</th>
                        <th>Detalhamento das Formas de Pagamento</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ( ! empty( $linhas_dados ) ) : ?>
                        <?php foreach ( $linhas_dados as $l ) : ?>
                            <tr>
                                <td><strong>#<?php echo esc_html( $l['numero'] ); ?></strong></td>
                                <td><?php echo esc_html( $l['data'] ); ?></td>
                                <td><?php echo esc_html( $l['cliente'] ); ?></td>
                                <td><strong><?php echo esc_html( $l['area'] ); ?></strong></td>
                                <td><?php echo esc_html( $l['status'] ); ?></td>
                                <td><?php echo esc_html( $l['origem'] ); ?></td>
                                <td style="color:#6d28d9; font-weight:600;">R$ <?php echo number_format( $l['merc_loja'], 2, ',', '.' ); ?></td>
                                <td>R$ <?php echo number_format( $l['total'], 2, ',', '.' ); ?></td>
                                <td>R$ <?php echo number_format( $l['desconto'], 2, ',', '.' ); ?></td>
                                <td style="color:#0369a1; font-weight:600;">R$ <?php echo number_format( $l['troca'], 2, ',', '.' ); ?></td>
                                <td style="color:#15803d; font-weight:600;">R$ <?php echo number_format( $l['ja_pago'], 2, ',', '.' ); ?></td>
                                <td style="color:#b91c1c; font-weight:600;">R$ <?php echo number_format( $l['saldo'], 2, ',', '.' ); ?></td>
                                <td><?php echo esc_html( $l['pagamentos'] ); ?><?php if ( ! empty( $l['motivo_troca'] ) ) : ?><div style="font-size:10px; color:#0369a1; margin-top:2px;">🔄 <?php echo esc_html( $l['motivo_troca'] ); ?></div><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr class="tfoot-row">
                            <td colspan="6">TOTAIS CONSOLIDADOS DO PERÍODO (<?php echo count( $linhas_dados ); ?> pedidos)</td>
                            <td style="color:#6d28d9;">R$ <?php echo number_format( $soma_merc_loja, 2, ',', '.' ); ?></td>
                            <td>R$ <?php echo number_format( $soma_valor_pedidos, 2, ',', '.' ); ?></td>
                            <td>R$ <?php echo number_format( $soma_descontos, 2, ',', '.' ); ?></td>
                            <td style="color:#0369a1;">R$ <?php echo number_format( $soma_trocas, 2, ',', '.' ); ?></td>
                            <td style="color:#15803d;">R$ <?php echo number_format( $soma_ja_pago, 2, ',', '.' ); ?></td>
                            <td style="color:#b91c1c;">R$ <?php echo number_format( $soma_saldo_receber, 2, ',', '.' ); ?></td>
                            <td></td>
                        </tr>
                    <?php else : ?>
                        <tr><td colspan="13" style="text-align:center; padding:16px;">Nenhum pedido encontrado para os filtros selecionados.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>

            <script>
                window.addEventListener('load', function() {
                    setTimeout(function() { window.print(); }, 350);
                });
            </script>
        </body>
        </html>
        <?php
        exit;
    }
} );

/**
 * 13. Renderiza a página de listagem ULTRA-RÁPIDA: Financeiro > Pedidos para Acerto.
 */
function renderizar_pagina_listagem_financeiro_diaadia() {
    $usuario_atual     = wp_get_current_user();
    $eh_apenas_estoque = sunday_usuario_eh_apenas_estoque( $usuario_atual );
    $resultado         = sunday_consultar_pedidos_financeiro_filtrados( array( 'incluir_analytics' => true ) );
    $analytics       = $resultado['analytics'];
    $order_ids       = $resultado['order_ids'];
    $total_registros = $resultado['total_registros'];
    $total_paginas   = $resultado['total_paginas'];
    $paged           = $resultado['paged'];
    $periodo         = $resultado['periodo'];
    $tipo_data       = $resultado['tipo_data'] ?? 'criacao';
    $data_inicio     = $resultado['data_inicio'];
    $data_fim        = $resultado['data_fim'];
    $busca           = $resultado['busca'];
    $filtro_area     = $resultado['filtro_area'];
    $filtro_st       = $resultado['filtro_st'];
    $filtro_fp       = $resultado['filtro_fp'];
    $visao_global    = $resultado['visao_global'];

    $pedidos_pagina = array();
    if ( ! empty( $order_ids ) ) {
        update_meta_cache( 'post', array_map( 'intval', $order_ids ) );
        foreach ( $order_ids as $oid ) {
            $p_obj = wc_get_order( (int) $oid );
            if ( $p_obj ) {
                $pedidos_pagina[] = $p_obj;
            }
        }
    }

    $url_export_csv = add_query_arg( 'sunday_export', 'csv' );
    $url_export_pdf = add_query_arg( 'sunday_export', 'pdf' );
    ?>
    <style>
        .sunday-fin-toolbar { background:#fff; border:1px solid #cbd5e1; border-radius:8px; padding:14px 16px; margin:14px 0; box-shadow:0 1px 2px rgba(0,0,0,0.03); }
        .sunday-fin-row { display:flex; flex-wrap:wrap; gap:12px; align-items:center; justify-content:space-between; }
        .sunday-fin-chips { display:flex; gap:6px; flex-wrap:wrap; align-items:center; }
        .sunday-fin-chip { text-decoration:none; padding:5px 11px; border-radius:6px; font-size:12.5px; font-weight:600; border:1px solid #cbd5e1; background:#f8fafc; color:#334155; transition:all 0.15s; }
        .sunday-fin-chip:hover { background:#e2e8f0; color:#0f172a; }
        .sunday-fin-chip.active { background:#0284c7; color:#fff; border-color:#0284c7; }
        .sunday-fin-badge { display:inline-block; padding:3px 8px; border-radius:999px; font-size:11.5px; font-weight:700; }
        .sunday-fin-badge.pronto { background:#e0f2fe; color:#0369a1; }
        .sunday-fin-badge.parcial { background:#fef3c7; color:#b45309; }
        .sunday-fin-badge.concluido { background:#dcfce7; color:#15803d; }
        .sunday-fin-badge.cancelado { background:#fee2e2; color:#991b1b; }
        .sunday-fin-summary-bar { position:sticky; bottom:10px; background:#0f172a; color:#fff; padding:12px 20px; border-radius:8px; margin-top:18px; display:flex; justify-content:space-between; align-items:center; box-shadow:0 -2px 10px rgba(0,0,0,0.12); z-index:10; }
        .sunday-fin-paginacao-bottom { margin-top:12px !important; margin-bottom:26px !important; }
        .btn-export-excel { background:#15803d !important; border-color:#15803d !important; color:#fff !important; font-weight:600 !important; }
        .btn-export-excel:hover { background:#166534 !important; }
        .btn-export-pdf { background:#b91c1c !important; border-color:#b91c1c !important; color:#fff !important; font-weight:600 !important; }
        .btn-export-pdf:hover { background:#991b1b !important; }
        .sunday-kpi-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(180px, 1fr)); gap:12px; margin:14px 0; }
        .sunday-kpi-card { background:#fff; border:1px solid #e2e8f0; border-radius:10px; padding:14px 16px; box-shadow:0 1px 3px rgba(0,0,0,0.04); position:relative; overflow:hidden; }
        .sunday-kpi-card::before { content:''; position:absolute; left:0; top:0; bottom:0; width:4px; }
        .sunday-kpi-card.blue::before { background:#0284c7; }
        .sunday-kpi-card.green::before { background:#16a34a; }
        .sunday-kpi-card.red::before { background:#dc2626; }
        .sunday-kpi-card.amber::before { background:#d97706; }
        .sunday-kpi-card.purple::before { background:#7c3aed; }
        .sunday-kpi-label { font-size:11px; font-weight:700; text-transform:uppercase; color:#64748b; letter-spacing:0.4px; }
        .sunday-kpi-val { font-size:21px; font-weight:800; color:#0f172a; margin:4px 0 2px 0; }
        .sunday-kpi-sub { font-size:11.5px; color:#64748b; }
        .sunday-kpi-progress { height:5px; background:#e2e8f0; border-radius:999px; margin-top:8px; overflow:hidden; }
        .sunday-kpi-progress-bar { height:100%; background:#16a34a; border-radius:999px; }
        .sunday-charts-grid { display:grid; grid-template-columns:2fr 1fr; gap:14px; margin:14px 0; }
        @media (max-width: 960px) { .sunday-charts-grid { grid-template-columns:1fr; } }
        .sunday-chart-box { background:#fff; border:1px solid #e2e8f0; border-radius:10px; padding:16px; box-shadow:0 1px 3px rgba(0,0,0,0.04); }
        .sunday-chart-title { font-size:13.5px; font-weight:700; color:#0f172a; margin:0 0 10px 0; display:flex; justify-content:space-between; align-items:center; }
    </style>

    <div class="wrap">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
            <h1 style="display:flex; align-items:center; gap:10px; margin:0;">
                <span class="dashicons dashicons-money-alt" style="font-size:28px; width:28px; height:28px; color:#0284c7;"></span>
                Financeiro — Controle de Recebimentos e Caixa
            </h1>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <?php if ( ! $eh_apenas_estoque ) : ?>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=financeiro-loja-venda-direta' ) ); ?>" class="button button-primary" style="background:#7c3aed; border-color:#7c3aed; font-weight:700;">
                        🏪 + Nova Venda Direta da Loja
                    </a>
                <?php endif; ?>
                <a href="<?php echo esc_url( $url_export_csv ); ?>" class="button btn-export-excel">
                    📊 Exportar Excel (.CSV)
                </a>
                <a href="<?php echo esc_url( $url_export_pdf ); ?>" target="_blank" class="button btn-export-pdf">
                    📄 Exportar PDF / Imprimir Relatório
                </a>
            </div>
        </div>

        <?php if ( isset( $_GET['acerto'] ) && $_GET['acerto'] === 'sucesso' ) :
            $ok_label = '';
            if ( ! empty( $_GET['pedidos_ok'] ) ) {
                $ids_ok = array_filter( array_map( 'intval', explode( ',', sanitize_text_field( wp_unslash( $_GET['pedidos_ok'] ) ) ) ) );
                $nums_ok = array();
                foreach ( $ids_ok as $id_ok ) {
                    $o_ok = wc_get_order( $id_ok );
                    $nums_ok[] = '#' . ( $o_ok ? $o_ok->get_order_number() : $id_ok );
                }
                if ( ! empty( $nums_ok ) ) {
                    $ok_label = ' (' . implode( ', ', $nums_ok ) . ')';
                }
            }
        ?>
            <div style="margin:14px 0; padding:14px 18px; background:#dcfce7; border:1px solid #86efac; border-left:5px solid #16a34a; border-radius:8px; color:#14532d; font-size:13.5px; display:flex; align-items:center; justify-content:space-between;">
                <div>
                    <strong>✅ Acerto Financeiro Confirmado com Sucesso<?php echo esc_html( $ok_label ); ?>!</strong><br>
                    Os pagamentos, descontos/devoluções e dados para o Bling foram gravados e os cartões e gráficos abaixo já estão atualizados.
                </div>
            </div>
        <?php endif; ?>
        <?php if ( isset( $_GET['cancelado_ok'] ) ) : ?>
            <div class="notice notice-warning is-dismissible"><p><strong>❌ Pedido cancelado pela Loja com sucesso!</strong> O pedido foi marcado como <em>Cancelado Loja</em> e sinalizado para o Estoque recolher as peças.</p></div>
        <?php endif; ?>
        <?php if ( isset( $_GET['retorno_ok'] ) ) :
            $tipo_ret_ok = sanitize_key( wp_unslash( $_GET['retorno_ok'] ) );
            $num_ret_est = sanitize_text_field( wp_unslash( $_GET['pedido_ret_est'] ?? '' ) );
            $lbl_ped_ret = $num_ret_est !== '' ? ' (Pedido #' . $num_ret_est . ')' : '';
            if ( $tipo_ret_ok === 'parcial' ) : ?>
                <div style="margin:14px 0; padding:14px 18px; background:#fffbeb; border:1px solid #fcd34d; border-left:5px solid #d97706; border-radius:8px; color:#78350f; font-size:13.5px;">
                    <strong>✅ Conferência física da Devolução Parcial registrada<?php echo esc_html( $lbl_ped_ret ); ?>!</strong><br>
                    O retorno físico das peças foi confirmado e os valores financeiros do pedido permanecem inalterados.<br>
                    <strong>⚠️ Atenção Estoque:</strong> em devoluções parciais (registradas por valor), <strong>os SKUs NÃO são repostos automaticamente no WooCommerce</strong>. Lembre-se de ajustar manualmente o estoque das peças devolvidas nos produtos correspondentes.
                </div>
            <?php else : ?>
                <div class="notice notice-success is-dismissible"><p><strong>✅ Conferência de Estoque registrada<?php echo esc_html( $lbl_ped_ret ); ?>!</strong> O retorno físico das peças foi confirmado com sucesso<?php echo $tipo_ret_ok === 'cancelado' ? ' e os itens do cancelamento foram restaurados no WooCommerce' : ''; ?>.</p></div>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ( isset( $_GET['retificado_ok'] ) ) :
            $num_ret = sanitize_text_field( wp_unslash( $_GET['pedido_ret'] ?? '' ) );
        ?>
            <div style="margin:14px 0; padding:14px 18px; background:#eff6ff; border:1px solid #93c5fd; border-left:5px solid #2563eb; border-radius:8px; color:#1e3a8a; font-size:13.5px;">
                <strong>✏️ Retificação de Pagamento Registrada com Sucesso (Pedido <?php echo esc_html( $num_ret ); ?>)!</strong><br>
                As novas formas de pagamento já estão valendo nos gráficos, relatórios e para o Bling, e o histórico <em>Antes &rarr; Depois</em> com o motivo foi gravado na auditoria do pedido.
            </div>
        <?php endif; ?>
        <?php if ( isset( $_GET['cliente_editado_ok'] ) ) :
            $num_ce = sanitize_text_field( wp_unslash( $_GET['pedido_ce'] ?? '' ) );
        ?>
            <div style="margin:14px 0; padding:14px 18px; background:#eff6ff; border:1px solid #93c5fd; border-left:5px solid #2563eb; border-radius:8px; color:#1e3a8a; font-size:13.5px;">
                <strong>📝 Nome do Cliente (Manual) Atualizado (Pedido <?php echo esc_html( $num_ce ); ?>)!</strong><br>
                A alteração já está sincronizada no Painel Financeiro e no WooCommerce, com registro <em>Antes &rarr; Depois</em> na auditoria do pedido.
            </div>
        <?php endif; ?>

        <!-- BARRA DE FILTROS INTUITIVA E RÁPIDA -->
        <div class="sunday-fin-toolbar">
            <form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
                <input type="hidden" name="page" value="financeiro-loja">
                <input type="hidden" name="periodo" id="input_periodo" value="<?php echo esc_attr( $periodo ); ?>">

                <?php $url_chips_limpa = remove_query_arg( array( 'acerto', 'pedidos_ok', 'cancelado_ok', 'retorno_ok', 'pedido_ret_est', 'retificado_ok', 'pedido_ret', 'sunday_export', 'cliente_editado_ok', 'pedido_ce' ) ); ?>
                <div class="sunday-fin-row" style="margin-bottom: 12px; padding-bottom: 12px; border-bottom: 1px solid #f1f5f9;">
                    <div class="sunday-fin-chips">
                        <strong style="margin-right:4px; color:#0f172a;">📅 Período Rápido:</strong>
                        <a href="<?php echo esc_url( add_query_arg( array( 'periodo' => 'hoje', 'paged' => 1, 'data_inicio' => false, 'data_fim' => false ), $url_chips_limpa ) ); ?>" class="sunday-fin-chip <?php echo $periodo === 'hoje' ? 'active' : ''; ?>">Hoje</a>
                        <a href="<?php echo esc_url( add_query_arg( array( 'periodo' => '7d', 'paged' => 1, 'data_inicio' => false, 'data_fim' => false ), $url_chips_limpa ) ); ?>" class="sunday-fin-chip <?php echo $periodo === '7d' ? 'active' : ''; ?>">Últimos 7 dias</a>
                        <a href="<?php echo esc_url( add_query_arg( array( 'periodo' => '30d', 'paged' => 1, 'data_inicio' => false, 'data_fim' => false ), $url_chips_limpa ) ); ?>" class="sunday-fin-chip <?php echo $periodo === '30d' ? 'active' : ''; ?>">Últimos 30 dias</a>
                        <a href="<?php echo esc_url( add_query_arg( array( 'periodo' => 'mes', 'paged' => 1, 'data_inicio' => false, 'data_fim' => false ), $url_chips_limpa ) ); ?>" class="sunday-fin-chip <?php echo $periodo === 'mes' ? 'active' : ''; ?>">Este Mês</a>
                        <a href="<?php echo esc_url( add_query_arg( array( 'periodo' => 'todos', 'paged' => 1, 'data_inicio' => false, 'data_fim' => false ), $url_chips_limpa ) ); ?>" class="sunday-fin-chip <?php echo $periodo === 'todos' ? 'active' : ''; ?>">Histórico Completo</a>
                    </div>

                    <?php if ( $visao_global ) : ?>
                    <div class="sunday-fin-chips">
                        <strong style="margin-right:4px; color:#0f172a;">🏪 Loja / Área:</strong>
                        <a href="<?php echo esc_url( add_query_arg( array( 'filtro_area' => '', 'paged' => 1 ), $url_chips_limpa ) ); ?>" class="sunday-fin-chip <?php echo $filtro_area === '' ? 'active' : ''; ?>">Todas</a>
                        <a href="<?php echo esc_url( add_query_arg( array( 'filtro_area' => 'L1', 'paged' => 1 ), $url_chips_limpa ) ); ?>" class="sunday-fin-chip <?php echo $filtro_area === 'L1' ? 'active' : ''; ?>">L1 (Loja 1)</a>
                        <a href="<?php echo esc_url( add_query_arg( array( 'filtro_area' => 'L3', 'paged' => 1 ), $url_chips_limpa ) ); ?>" class="sunday-fin-chip <?php echo $filtro_area === 'L3' ? 'active' : ''; ?>">L3 (Loja 3)</a>
                        <a href="<?php echo esc_url( add_query_arg( array( 'filtro_area' => 'L2', 'paged' => 1 ), $url_chips_limpa ) ); ?>" class="sunday-fin-chip <?php echo $filtro_area === 'L2' ? 'active' : ''; ?>">L2 (Representantes)</a>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="sunday-fin-row">
                    <div style="display:flex; flex-wrap:wrap; gap:10px; align-items:center;">
                        <div>
                            <label for="busca_pedido" style="font-weight:600; font-size:12px;">🔍 Nº Pedido ou Cliente:</label><br>
                            <input type="text" name="busca_pedido" id="busca_pedido" value="<?php echo esc_attr( $busca ); ?>" placeholder="Ex: 491914 ou Nome" style="width:170px;">
                        </div>

                        <div>
                            <label for="tipo_data" style="font-weight:600; font-size:12px;">🗓️ Filtrar Data Por:</label><br>
                            <select name="tipo_data" id="tipo_data">
                                <option value="criacao" <?php selected( $tipo_data, 'criacao' ); ?>>📅 Criação do Pedido</option>
                                <option value="fechamento" <?php selected( $tipo_data, 'fechamento' ); ?>>💰 Fechamento Financeiro (Lojas)</option>
                                <option value="estoque" <?php selected( $tipo_data, 'estoque' ); ?>>📦 Liberação do Estoque (Prontos)</option>
                            </select>
                        </div>

                        <div>
                            <label for="data_inicio" style="font-weight:600; font-size:12px;">De (Data Inicial):</label><br>
                            <input type="date" name="data_inicio" id="data_inicio" value="<?php echo esc_attr( $data_inicio ); ?>" onchange="document.getElementById('input_periodo').value='custom';">
                        </div>

                        <div>
                            <label for="data_fim" style="font-weight:600; font-size:12px;">Até (Data Final):</label><br>
                            <input type="date" name="data_fim" id="data_fim" value="<?php echo esc_attr( $data_fim ); ?>" onchange="document.getElementById('input_periodo').value='custom';">
                        </div>

                        <div>
                            <label for="filtro_st" style="font-weight:600; font-size:12px;">Momento / Situação (Estoque vs Lojas):</label><br>
                            <select name="filtro_st" id="filtro_st">
                                <option value="todos_status" <?php selected( $filtro_st, 'todos_status' ); ?>>📋 Todos (Prontos Estoque + Concluídos Lojas + Cancelados)</option>
                                <option value="pendentes" <?php selected( $filtro_st, 'pendentes' ); ?>>📦⏳ Pendentes c/ Cliente (Prontos Estoque + Parciais)</option>
                                <option value="liberado" <?php selected( $filtro_st, 'liberado' ); ?>>📦 Pedido Pronto — Fechado pelo Estoque (Aberto p/ Loja)</option>
                                <option value="parcial" <?php selected( $filtro_st, 'parcial' ); ?>>🟡 Pago Parcialmente na Loja (Falta restante)</option>
                                <option value="concluido" <?php selected( $filtro_st, 'concluido' ); ?>>✅ Concluído Financeiramente — Fechado pelas Lojas (100% Pago)</option>
                                <option value="com_devolucao" <?php selected( $filtro_st, 'com_devolucao' ); ?>>↩️ Com Devolução p/ Conferir Estoque</option>
                                <option value="cancelado_loja" <?php selected( $filtro_st, 'cancelado_loja' ); ?>>❌ Cancelados pela Loja</option>
                            </select>
                        </div>

                        <div>
                            <label for="filtro_fp" style="font-weight:600; font-size:12px;">💳 Forma de Pagamento:</label><br>
                            <select name="filtro_fp" id="filtro_fp">
                                <option value="" <?php selected( $filtro_fp, '' ); ?>>Todas as Formas</option>
                                <option value="Boleto" <?php selected( $filtro_fp, 'Boleto' ); ?>>🧾 Boleto Bancário</option>
                                <option value="Crédito" <?php selected( $filtro_fp, 'Crédito' ); ?>>💳 Cartão de Crédito</option>
                                <option value="Débito" <?php selected( $filtro_fp, 'Débito' ); ?>>💳 Cartão de Débito</option>
                                <option value="Pix" <?php selected( $filtro_fp, 'Pix' ); ?>>💠 Pix</option>
                                <option value="Dinheiro" <?php selected( $filtro_fp, 'Dinheiro' ); ?>>💵 Dinheiro</option>
                                <option value="Depósito" <?php selected( $filtro_fp, 'Depósito' ); ?>>🏦 Depósito (Todos os Bancos)</option>
                                <option value="Depósito (Bradesco)" <?php selected( $filtro_fp, 'Depósito (Bradesco)' ); ?>>🏦 Depósito (Bradesco)</option>
                                <option value="Depósito (Itaú)" <?php selected( $filtro_fp, 'Depósito (Itaú)' ); ?>>🏦 Depósito (Itaú)</option>
                                <option value="Cheque" <?php selected( $filtro_fp, 'Cheque' ); ?>>📄 Cheque</option>
                                <option value="Troca de Mercadoria" <?php selected( $filtro_fp, 'Troca de Mercadoria' ); ?>>🔄 Troca de Mercadoria</option>
                            </select>
                        </div>

                        <?php if ( $visao_global ) : ?>
                            <input type="hidden" name="filtro_area" value="<?php echo esc_attr( $filtro_area ); ?>">
                        <?php endif; ?>

                        <div style="padding-top:18px;">
                            <button type="submit" class="button button-primary">Filtrar Pedidos</button>
                            <a href="<?php echo esc_url( admin_url( 'admin.php?page=financeiro-loja&periodo=7d' ) ); ?>" class="button">Limpar</a>
                        </div>
                    </div>

                    <div style="text-align:right; font-size:13px; color:#475569;">
                        Encontrados: <strong style="color:#0f172a; font-size:15px;"><?php echo number_format_i18n( $total_registros ); ?></strong> pedido(s)
                        <?php if ( $total_paginas > 1 ) : ?>
                            <br><span style="font-size:11.5px;">Página <?php echo esc_html( $paged ); ?> de <?php echo esc_html( $total_paginas ); ?></span>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>

        <?php
        $pct_recebido = ( $analytics['total_valor'] > 0 ) ? min( 100, round( ( $analytics['total_recebido'] / $analytics['total_valor'] ) * 100, 1 ) ) : 0;

        // Prepara dados do Gráfico 1: Evolução por Dia (limita visualmente aos últimos 15 dias com movimento para não poluir)
        $dias_slice = array_slice( $analytics['por_dia'], -15, 15, true );
        $chart_dias_labels    = array();
        $chart_dias_pendente  = array();
        $chart_dias_concluido = array();
        foreach ( $dias_slice as $d_key => $d_val ) {
            $chart_dias_labels[]    = ( $d_key !== 'Sem data' ) ? date_i18n( 'd/m', strtotime( $d_key ) ) : 'N/D';
            $chart_dias_pendente[]  = round( $d_val['pendente'], 2 );
            $chart_dias_concluido[] = round( $d_val['concluido'], 2 );
        }

        // Prepara dados do Gráfico 2: Formas de Pagamento (se houver recebimentos) OU Distribuição por Loja/Área
        $tem_pagamentos_chart = ( $analytics['total_recebido'] > 0 || $analytics['total_trocas'] > 0 );
        $chart_rosca_titulo   = $tem_pagamentos_chart ? '💠 Entradas por Forma de Pagamento' : '🏪 Volume de Pedidos por Loja / Área';
        $chart_rosca_labels   = array();
        $chart_rosca_values   = array();
        if ( $tem_pagamentos_chart ) {
            foreach ( $analytics['por_modalidade'] as $m_nome => $m_val ) {
                if ( $m_val > 0 ) {
                    $chart_rosca_labels[] = $m_nome;
                    $chart_rosca_values[] = round( $m_val, 2 );
                }
            }
        } else {
            foreach ( $analytics['por_area'] as $a_nome => $a_val ) {
                $lbl = ( $a_nome === 'L1' ) ? 'Loja 1 (L1)' : ( ( $a_nome === 'L3' ) ? 'Loja 3 (L3)' : ( ( $a_nome === 'L2' ) ? 'Representantes (L2)' : $a_nome ) );
                $chart_rosca_labels[] = $lbl;
                $chart_rosca_values[] = round( $a_val['total'], 2 );
            }
        }
        ?>

        <!-- 4 CARDS KPI EXECUTIVOS -->
        <div class="sunday-kpi-grid">
            <div class="sunday-kpi-card blue">
                <div class="sunday-kpi-label">📦 Total em Pedidos (Período)</div>
                <div class="sunday-kpi-val">R$ <?php echo number_format( $analytics['total_valor'], 2, ',', '.' ); ?></div>
                <div class="sunday-kpi-sub"><strong><?php echo number_format_i18n( $analytics['qtd_concluidos'] ); ?></strong> concluído(s) Loja · <strong><?php echo number_format_i18n( $analytics['qtd_pendentes'] ); ?></strong> pronto(s)/pendente(s)</div>
            </div>

            <div class="sunday-kpi-card green">
                <div class="sunday-kpi-label">💵 Já Recebido no Caixa</div>
                <div class="sunday-kpi-val" style="color:#15803d;">R$ <?php echo number_format( $analytics['total_recebido'], 2, ',', '.' ); ?></div>
                <div class="sunday-kpi-sub"><strong><?php echo esc_html( $pct_recebido ); ?>%</strong> do valor total recebido</div>
                <div class="sunday-kpi-progress"><div class="sunday-kpi-progress-bar" style="width:<?php echo esc_attr( $pct_recebido ); ?>%;"></div></div>
                <?php if ( ( $periodo === 'todos' || ( ! empty( $data_inicio ) && $data_inicio < '2026-11-24' ) ) && abs( ( $analytics['total_recebido'] + $analytics['total_pendente'] ) - $analytics['total_valor'] ) > 0.05 ) : ?>
                    <div style="font-size:10.5px; color:#475569; margin-top:6px; line-height:1.35;">ℹ️ <em>Recebimentos detalhados registrados a partir de 24/11/2026 (pedidos antigos já concluídos não entram nesta soma).</em></div>
                <?php endif; ?>
            </div>

            <div class="sunday-kpi-card red">
                <div class="sunday-kpi-label">⏳ Saldo Pendente a Receber</div>
                <div class="sunday-kpi-val" style="color:#b91c1c;">R$ <?php echo number_format( $analytics['total_pendente'], 2, ',', '.' ); ?></div>
                <div class="sunday-kpi-sub"><strong><?php echo number_format_i18n( $analytics['qtd_pendentes'] ); ?></strong> pedido(s) aguardando acerto</div>
            </div>

            <div class="sunday-kpi-card purple">
                <div class="sunday-kpi-label">🏪 Retirado Direto da Loja</div>
                <div class="sunday-kpi-val" style="color:#6d28d9;">R$ <?php echo number_format( $analytics['total_mercadoria_loja'], 2, ',', '.' ); ?></div>
                <div class="sunday-kpi-sub">Peças da prateleira da loja (fora do Galpão)</div>
            </div>

            <div class="sunday-kpi-card" style="border-left:4px solid #475569;">
                <div class="sunday-kpi-label">🚚 Fretes à Parte (Fora do Pedido)</div>
                <div class="sunday-kpi-val" style="color:#334155;">R$ <?php echo number_format( $analytics['total_frete_apartado'], 2, ',', '.' ); ?></div>
                <div class="sunday-kpi-sub">Registro informativo — não entra no caixa/baixa</div>
            </div>

            <div class="sunday-kpi-card amber">
                <div class="sunday-kpi-label">🏷️ Descontos Concedidos</div>
                <div class="sunday-kpi-val" style="color:#b45309;">R$ <?php echo number_format( $analytics['total_descontos'], 2, ',', '.' ); ?></div>
                <div class="sunday-kpi-sub">Abatimentos registrados no acerto</div>
            </div>

            <div class="sunday-kpi-card" style="border-left:4px solid #0284c7;">
                <div class="sunday-kpi-label">🔄 Trocas de Mercadoria</div>
                <div class="sunday-kpi-val" style="color:#0369a1;">R$ <?php echo number_format( $analytics['total_trocas'], 2, ',', '.' ); ?></div>
                <div class="sunday-kpi-sub">Créditos por troca (não entram no caixa)</div>
            </div>
        </div>

        <!-- GRÁFICOS INTERATIVOS -->
        <div style="text-align:right; margin-bottom:6px;">
            <button type="button" id="btn-toggle-graficos" class="button button-small">📊 Ocultar / Mostrar Gráficos</button>
        </div>
        <div id="sunday-charts-container" class="sunday-charts-grid">
            <div class="sunday-chart-box">
                <div class="sunday-chart-title">
                    <span>📈 Evolução Diária no Período (Em Aberto vs. Concluídos)</span>
                    <span style="font-size:11px; color:#64748b; font-weight:500;">Passe o mouse nas barras para ver os valores</span>
                </div>
                <div style="height:220px; position:relative;">
                    <canvas id="sundayChartBarras"></canvas>
                </div>
            </div>

            <div class="sunday-chart-box">
                <div class="sunday-chart-title">
                    <span><?php echo esc_html( $chart_rosca_titulo ); ?></span>
                </div>
                <div style="height:220px; position:relative;">
                    <canvas id="sundayChartRosca"></canvas>
                </div>
            </div>
        </div>

        <?php sunday_renderizar_modal_editar_cliente_manual(); ?>
    <script src="<?php echo esc_url( content_url( 'uploads/sunday-assets/chart.umd.min.js?ver=4.4.3' ) ); ?>"></script>
        <script>
        document.addEventListener('DOMContentLoaded', function() {
            const btnToggle = document.getElementById('btn-toggle-graficos');
            const boxCharts = document.getElementById('sunday-charts-container');
            if (btnToggle && boxCharts) {
                btnToggle.addEventListener('click', function() {
                    boxCharts.style.display = (boxCharts.style.display === 'none') ? 'grid' : 'none';
                });
            }

            if (typeof Chart === 'undefined') return;

            const fmtBRL = (v) => Number(v).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });

            // Gráfico 1: Barras Empilhadas por Dia
            const ctxBarras = document.getElementById('sundayChartBarras');
            if (ctxBarras) {
                new Chart(ctxBarras, {
                    type: 'bar',
                    data: {
                        labels: <?php echo wp_json_encode( $chart_dias_labels ); ?>,
                        datasets: [
                            {
                                label: 'Aguardando Acerto (R$)',
                                data: <?php echo wp_json_encode( $chart_dias_pendente ); ?>,
                                backgroundColor: '#38bdf8',
                                borderRadius: 4
                            },
                            {
                                label: 'Já Concluídos (R$)',
                                data: <?php echo wp_json_encode( $chart_dias_concluido ); ?>,
                                backgroundColor: '#16a34a',
                                borderRadius: 4
                            }
                        ]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: { position: 'bottom', labels: { boxWidth: 12, font: { size: 11 } } },
                            tooltip: {
                                callbacks: {
                                    label: function(ctx) { return ctx.dataset.label + ': ' + fmtBRL(ctx.raw); }
                                }
                            }
                        },
                        scales: {
                            x: { stacked: true, grid: { display: false } },
                            y: {
                                stacked: true,
                                ticks: {
                                    callback: function(value) { return 'R$ ' + value.toLocaleString('pt-BR'); },
                                    font: { size: 10.5 }
                                }
                            }
                        }
                    }
                });
            }

            // Gráfico 2: Rosca (Formas de Pagamento ou Áreas/Lojas)
            const ctxRosca = document.getElementById('sundayChartRosca');
            if (ctxRosca) {
                new Chart(ctxRosca, {
                    type: 'doughnut',
                    data: {
                        labels: <?php echo wp_json_encode( $chart_rosca_labels ); ?>,
                        datasets: [{
                            data: <?php echo wp_json_encode( $chart_rosca_values ); ?>,
                            backgroundColor: ['#0284c7', '#16a34a', '#f59e0b', '#8b5cf6', '#ec4899', '#14b8a6', '#64748b', '#0d9488'],
                            borderWidth: 2,
                            borderColor: '#ffffff'
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        cutout: '62%',
                        plugins: {
                            legend: { position: 'right', labels: { boxWidth: 11, font: { size: 11 } } },
                            tooltip: {
                                callbacks: {
                                    label: function(ctx) { return ctx.label + ': ' + fmtBRL(ctx.raw); }
                                }
                            }
                        }
                    }
                });
            }
        });
        </script>

        <div style="overflow-x:auto;">
        <table class="wp-list-table widefat fixed striped" style="min-width:760px;">
            <thead>
            <tr>
                <th class="check-column">
                    <?php if ( ! $eh_apenas_estoque ) : ?>
                        <input type="checkbox" id="cb-select-all-financeiro"/>
                    <?php endif; ?>
                </th>
                <th style="width:130px;">Pedido / Data</th>
                <th>Cliente</th>
                <th style="width:60px;">Área</th>
                <th style="width:110px;">Valor Total</th>
                <th style="width:110px;">Já Pago</th>
                <th style="width:120px;">Saldo a Receber</th>
                <th style="width:135px;">Status</th>
                <th>Formas de Pagamento / Ação</th>
            </tr>
            </thead>
            <tbody>
            <?php if ( ! empty( $pedidos_pagina ) ) : ?>
                <?php foreach ( $pedidos_pagina as $pedido ) :
                    $p_id           = $pedido->get_id();
                    $p_total        = round( (float) $pedido->get_total(), 2 );
                    $p_pagos        = listar_pagamentos_de_pedido_diaadia( $p_id );
                    $p_ja_pago      = array_sum( array_map( function( $p ) { return isset( $p['valor'] ) ? floatval( $p['valor'] ) : 0; }, $p_pagos ) );
                    $status_slug    = $pedido->get_status();
                    $is_concluido   = ( $status_slug === 'completed' );
                    $is_cancelado   = ( $status_slug === 'cancelado-loja' || $status_slug === 'cancelled' );
                    $is_parcial     = ( $status_slug === 'pago-aguardando-r' );
                    $val_dev_row    = sunday_obter_valor_devolucao_itens( $p_id );
                    $dev_pend_est   = get_post_meta( $p_id, '_devolucao_pendente_estoque', true );
                    $motivo_dev_row = get_post_meta( $p_id, '_motivo_devolucao_itens', true ) ?: get_post_meta( $p_id, '_motivo_cancelamento_loja', true );

                    if ( $is_cancelado || $is_concluido ) {
                        $p_saldo = 0.0;
                    } else {
                        $p_saldo = max( 0.0, round( $p_total - $p_ja_pago, 2 ) );
                    }

                    if ( $is_cancelado ) {
                        $status_nome  = '❌ Cancelado (Loja)';
                        $status_class = 'cancelado';
                    } elseif ( $is_concluido ) {
                        $status_nome  = '✅ Concluído (Loja)';
                        $status_class = 'concluido';
                    } elseif ( $is_parcial ) {
                        $status_nome  = '🟡 Pago Parcial (Loja)';
                        $status_class = 'parcial';
                    } else {
                        $status_nome  = '📦 Pronto (Estoque)';
                        $status_class = 'pronto';
                    }

                    $cliente_manual  = get_post_meta( $p_id, '_cliente_manual', true );
                    $data_criacao    = $pedido->get_date_created() ? $pedido->get_date_created()->format( 'd/m/Y H:i' ) : '';
                    $data_sep_raw    = get_post_meta( $p_id, '_data_separacao', true );
                    $data_sep_fmt    = ( ! empty( $data_sep_raw ) && strtotime( $data_sep_raw ) ) ? date_i18n( 'd/m H:i', strtotime( $data_sep_raw ) ) : '';
                    $data_loja_fmt   = ( $is_concluido && $pedido->get_date_completed() ) ? $pedido->get_date_completed()->format( 'd/m H:i' ) : '';
                    $url_acerto_ind  = admin_url( 'admin.php?page=financeiro-loja-acerto&pedido_ids=' . $p_id );
                    $resumo_pg       = sunday_obter_texto_resumo_pagamentos( $p_id );
                ?>
                    <tr>
                        <th class="check-column">
                            <?php if ( ! $is_concluido && ! $is_cancelado && ! $eh_apenas_estoque ) : ?>
                                <input type="checkbox" class="pedido-checkbox" value="<?php echo esc_attr( $p_id ); ?>" data-saldo="<?php echo esc_attr( $p_saldo ); ?>"/>
                            <?php endif; ?>
                        </th>
                        <td>
                            <strong><a href="<?php echo esc_url( $pedido->get_edit_order_url() ); ?>">#<?php echo esc_html( $pedido->get_order_number() ); ?></a></strong><br>
                            <span style="color:#64748b; font-size:11.5px;"><?php echo esc_html( $data_criacao ); ?></span>
                            <?php if ( $data_sep_fmt !== '' ) : ?>
                                <br><span style="color:#0369a1; font-size:10.5px;">📦 Estoque: <?php echo esc_html( $data_sep_fmt ); ?></span>
                            <?php endif; ?>
                            <?php if ( $data_loja_fmt !== '' ) : ?>
                                <br><span style="color:#15803d; font-size:10.5px; font-weight:600;">✅ Loja: <?php echo esc_html( $data_loja_fmt ); ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <strong><?php echo esc_html( $cliente_manual ?: $pedido->get_formatted_billing_full_name() ); ?></strong>
                            <?php if ( sunday_pode_editar_cliente_manual( $pedido, $usuario_atual ) ) : ?>
                                <button type="button" class="button-link btn-editar-cliente-manual"
                                    data-pid="<?php echo esc_attr( $p_id ); ?>"
                                    data-num="<?php echo esc_attr( $pedido->get_order_number() ); ?>"
                                    data-nome="<?php echo esc_attr( $cliente_manual ?: $pedido->get_formatted_billing_full_name() ); ?>"
                                    title="Editar Nome do Cliente (Manual) — registrado em auditoria"
                                    style="margin-left:4px; text-decoration:none; font-size:12.5px; cursor:pointer; vertical-align:middle;">✏️</button>
                            <?php endif; ?>
                            <?php
                            $val_ml_row = sunday_obter_valor_mercadoria_loja( $p_id );
                            $orig_row   = get_post_meta( $p_id, '_origem_venda', true );
                            if ( $orig_row === 'loja_direta' ) {
                                echo '<br><span style="display:inline-block; margin-top:2px; padding:1px 6px; border-radius:4px; background:#f3e8ff; color:#6d28d9; font-size:10.5px; font-weight:700;">🏪 Venda 100% da Loja</span>';
                            } elseif ( $val_ml_row > 0 ) {
                                echo '<br><span style="display:inline-block; margin-top:2px; padding:1px 6px; border-radius:4px; background:#f3e8ff; color:#6d28d9; font-size:10.5px; font-weight:700;">🏪 +R$ ' . number_format( $val_ml_row, 2, ',', '.' ) . ' retirado da Loja</span>';
                            }
                            $frete_ap_row = sunday_obter_frete_apartado( $p_id );
                            if ( $frete_ap_row > 0 ) {
                                echo '<br><span style="display:inline-block; margin-top:2px; padding:1px 6px; border-radius:4px; background:#f1f5f9; color:#334155; border:1px solid #cbd5e1; font-size:10.5px; font-weight:600;">🚚 Frete à parte: R$ ' . number_format( $frete_ap_row, 2, ',', '.' ) . ' (fora da baixa)</span>';
                            }
                            ?>
                        </td>
                        <td><strong><?php $area_row = get_post_meta( $p_id, '_area_pedido', true ); echo esc_html( ! empty( $area_row ) ? $area_row : ( function_exists( 'sunday_inferir_area_pedido' ) ? sunday_inferir_area_pedido( $pedido ) : '—' ) ); ?></strong></td>
                        <td><strong>R$ <?php echo number_format( $p_total, 2, ',', '.' ); ?></strong></td>
                        <td style="color:#15803d; font-weight:600;">R$ <?php echo number_format( $p_ja_pago, 2, ',', '.' ); ?></td>
                        <td style="color:<?php echo $p_saldo > 0 ? '#b91c1c' : '#64748b'; ?>; font-weight:700;">R$ <?php echo number_format( $p_saldo, 2, ',', '.' ); ?></td>
                        <td>
                            <span class="sunday-fin-badge <?php echo esc_attr( $status_class ); ?>">
                                <?php echo esc_html( $status_nome ); ?>
                            </span>
                        </td>
                        <td>
                            <?php if ( ! $is_concluido && ! $is_cancelado ) : ?>
                                <?php if ( ! $eh_apenas_estoque ) : ?>
                                    <a href="<?php echo esc_url( $url_acerto_ind ); ?>" class="button button-small button-primary">Receber / Acerto</a>
                                <?php else : ?>
                                    <span style="font-size:11px; color:#64748b;"><em>Aguardando acerto no caixa da Loja</em></span>
                                <?php endif; ?>
                                <?php if ( $resumo_pg !== '—' ) : ?>
                                    <div style="font-size:11px; color:#475569; margin-top:3px;"><?php echo esc_html( $resumo_pg ); ?></div>
                                    <?php if ( $is_parcial && ! $eh_apenas_estoque && ( $visao_global || sunday_pedido_no_mes_atual( $pedido ) ) ) :
                                        $url_ret_parcial = admin_url( 'admin.php?page=financeiro-loja-retificar&pedido_id=' . $p_id );
                                    ?>
                                        <div style="margin-top:3px;">
                                            <a href="<?php echo esc_url( $url_ret_parcial ); ?>" class="button button-small" style="font-size:10.5px; color:#1e40af; border-color:#93c5fd;">✏️ Corrigir / Retificar</a>
                                        </div>
                                    <?php endif; ?>
                                <?php endif; ?>
                            <?php elseif ( $is_cancelado ) : ?>
                                <span style="font-size:11.5px; color:#991b1b; font-weight:600;">❌ Cancelado (<?php echo esc_html( $motivo_dev_row ?: 'Sem motivo' ); ?>)</span>
                            <?php else : ?>
                                <span style="font-size:11.5px; color:#15803d; font-weight:600;">✅ <?php echo esc_html( $resumo_pg ); ?></span>
                                <?php if ( ! $eh_apenas_estoque ) :
                                    if ( $visao_global || sunday_pedido_no_mes_atual( $pedido ) ) :
                                        $url_retificar = admin_url( 'admin.php?page=financeiro-loja-retificar&pedido_id=' . $p_id );
                                ?>
                                    <div style="margin-top:4px;">
                                        <a href="<?php echo esc_url( $url_retificar ); ?>" class="button button-small" style="font-size:11px; color:#1e40af; border-color:#93c5fd;">✏️ Corrigir / Retificar</a>
                                    </div>
                                    <?php else : ?>
                                    <div style="margin-top:4px; font-size:10.5px; color:#64748b;">🔒 Mês fechado <em>(Retificação: Gerência/Admin)</em></div>
                                    <?php endif; ?>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if ( $val_dev_row > 0 ) : ?>
                                <div style="font-size:11px; color:#b45309; font-weight:600; margin-top:3px;">↩️ Devolução: -R$ <?php echo number_format( $val_dev_row, 2, ',', '.' ); ?><?php echo $motivo_dev_row ? ' (' . esc_html( $motivo_dev_row ) . ')' : ''; ?></div>
                            <?php endif; ?>
                            <?php
                            $estorno_sinal_dev = floatval( get_post_meta( $p_id, '_valor_estorno_sinal_devolucao', true ) );
                            if ( $estorno_sinal_dev > 0.005 ) :
                            ?>
                                <div style="margin-top:3px;">
                                    <span style="display:inline-block; padding:1px 6px; border-radius:4px; background:#eff6ff; color:#1d4ed8; font-size:10.5px; font-weight:700;">💸 Devolvido ao cliente: R$ <?php echo number_format( $estorno_sinal_dev, 2, ',', '.' ); ?></span>
                                </div>
                            <?php endif; ?>
                            <?php if ( $dev_pend_est === '1' ) : ?>
                                <div style="margin-top:4px;">
                                    <span style="display:inline-block; padding:2px 6px; border-radius:4px; background:#fef3c7; color:#92400e; font-size:10.5px; font-weight:700;">⚠️ Aguardando Conferência Estoque</span>
                                    <?php if ( $visao_global ) :
                                        $url_conf_ret = wp_nonce_url( add_query_arg( 'confirmar_retorno_estoque', $p_id ), 'sunday_retorno_estoque_' . $p_id );
                                    ?>
                                        <a href="<?php echo esc_url( $url_conf_ret ); ?>" class="button button-small" style="margin-top:3px; border-color:#16a34a; color:#15803d;">✅ Confirmar Retorno ao Estoque</a>
                                        <?php if ( ! $is_cancelado ) : ?>
                                            <div style="font-size:10px; color:#b45309; margin-top:2px;">ℹ️ Devolução parcial: ajustar SKU manualmente no Woo após conferir.</div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            <?php elseif ( $dev_pend_est === 'conferido' ) : ?>
                                <div style="font-size:10.5px; color:#15803d; margin-top:2px;">✔️ Retorno conferido pelo Estoque</div>
                            <?php endif; ?>
                            <?php
                            $motivo_troca_row = get_post_meta( $p_id, '_motivo_troca_mercadoria', true );
                            $troca_dest_row   = get_post_meta( $p_id, '_troca_destino', true );
                            $troca_pend_row   = get_post_meta( $p_id, '_troca_pendente_estoque', true );
                            if ( ! empty( $motivo_troca_row ) || $troca_pend_row === '1' || $troca_pend_row === 'conferido' ) :
                            ?>
                                <div style="font-size:11px; color:#0369a1; font-weight:600; margin-top:3px;">🔄 Troca: <?php echo esc_html( $motivo_troca_row ?: 'Mercadoria trocada' ); ?></div>
                                <?php if ( $troca_pend_row === '1' ) : ?>
                                    <div style="margin-top:3px;">
                                        <span style="display:inline-block; padding:2px 6px; border-radius:4px; background:#e0f2fe; color:#0369a1; font-size:10.5px; font-weight:700;">⚠️ Troca p/ Estoque: Aguardando Conferência</span>
                                        <?php if ( $visao_global ) :
                                            $url_conf_tr = wp_nonce_url( add_query_arg( 'confirmar_retorno_troca', $p_id ), 'sunday_retorno_troca_' . $p_id );
                                        ?>
                                            <a href="<?php echo esc_url( $url_conf_tr ); ?>" class="button button-small" style="margin-top:3px; border-color:#0284c7; color:#0369a1;">✅ Confirmar Recebimento da Troca</a>
                                        <?php endif; ?>
                                    </div>
                                <?php elseif ( $troca_pend_row === 'conferido' ) : ?>
                                    <div style="font-size:10.5px; color:#15803d; margin-top:2px;">✔️ Troca conferida pelo Estoque</div>
                                <?php elseif ( $troca_dest_row === 'loja' ) : ?>
                                    <div style="font-size:10.5px; color:#6d28d9; margin-top:2px;">🏪🔄 Troca pela Loja (Estoque ciente)</div>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php echo sunday_renderizar_badges_comprovantes( $p_id ); ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else : ?>
                <tr>
                    <td colspan="9" style="padding:20px; text-align:center; color:#64748b;">
                        Nenhum pedido encontrado neste período/situação. Dica: altere o período acima para <strong>"Últimos 30 dias"</strong> ou <strong>"Histórico Completo"</strong>.
                    </td>
                </tr>
            <?php endif; ?>
            </tbody>
        </table>
        </div>

        <!-- PAGINAÇÃO RÁPIDA -->
        <?php if ( $total_paginas > 1 ) : ?>
            <div class="tablenav bottom sunday-fin-paginacao-bottom">
                <div class="tablenav-pages">
                    <span class="displaying-num"><?php echo number_format_i18n( $total_registros ); ?> itens</span>
                    <span class="pagination-links">
                        <?php
                        echo paginate_links( array(
                            'base'      => add_query_arg( 'paged', '%#%' ),
                            'format'    => '',
                            'prev_text' => '&laquo; Anterior',
                            'next_text' => 'Próxima &raquo;',
                            'total'     => $total_paginas,
                            'current'   => $paged,
                        ) );
                        ?>
                    </span>
                </div>
            </div>
        <?php endif; ?>

        <!-- BARRA FLUTUANTE COM RESUMO DOS PEDIDOS SELECIONADOS -->
        <?php if ( ! $eh_apenas_estoque ) : ?>
        <div class="sunday-fin-summary-bar">
            <div>
                <span id="contador-selecionados" style="font-weight:700; color:#38bdf8;">0</span> pedido(s) selecionado(s) |
                Soma a Receber dos Selecionados: <strong id="soma-selecionados" style="color:#4ade80; font-size:15px;">R$ 0,00</strong>
            </div>
            <div>
                <button type="button" id="btn-fazer-acerto" class="button button-primary button-large" disabled style="background:#0284c7; border-color:#0284c7; font-weight:600;">
                    Fazer Acerto dos Selecionados &rarr;
                </button>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', function () {
        const btnAcerto    = document.getElementById('btn-fazer-acerto');
        if (!btnAcerto) return;
        const selectAll    = document.getElementById('cb-select-all-financeiro');
        const checkboxes   = document.querySelectorAll('.pedido-checkbox');
        const contadorEl   = document.getElementById('contador-selecionados');
        const somaEl       = document.getElementById('soma-selecionados');

        function atualizarResumoSelecao() {
            const marcados = Array.from(checkboxes).filter(cb => cb.checked);
            btnAcerto.disabled = marcados.length === 0;
            contadorEl.innerText = marcados.length;

            let soma = 0;
            marcados.forEach(cb => {
                soma += parseFloat(cb.getAttribute('data-saldo') || '0');
            });
            somaEl.innerText = soma.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
        }

        if (selectAll) {
            selectAll.addEventListener('change', function() {
                checkboxes.forEach(cb => { cb.checked = selectAll.checked; });
                atualizarResumoSelecao();
            });
        }
        checkboxes.forEach(cb => cb.addEventListener('change', atualizarResumoSelecao));

        btnAcerto.addEventListener('click', function () {
            const idsSelecionados = Array.from(document.querySelectorAll('.pedido-checkbox:checked')).map(cb => cb.value).join(',');
            if (idsSelecionados) {
                window.location.href = `admin.php?page=financeiro-loja-acerto&pedido_ids=${idsSelecionados}`;
            }
        });
        atualizarResumoSelecao();
    });
    </script>
    <?php
}

/**
 * 13-B. Helpers de identificação de mesmo cliente e rateio exato de desconto em lote.
 */
function sunday_identificar_cliente_pedido_lote( $pedido ) {
    if ( ! $pedido || ! is_a( $pedido, 'WC_Order' ) ) {
        return array( 'key' => '', 'label' => 'Pedido inválido', 'source' => 'none' );
    }
    $pid            = $pedido->get_id();
    $cliente_manual = get_post_meta( $pid, '_cliente_manual', true );
    if ( $cliente_manual === '' ) {
        $cliente_manual = $pedido->get_meta( '_cliente_manual' );
    }
    $cliente_manual = trim( preg_replace( '/\s+/', ' ', (string) $cliente_manual ) );
    if ( $cliente_manual !== '' ) {
        $norm = mb_strtolower( remove_accents( $cliente_manual ), 'UTF-8' );
        return array( 'key' => 'manual:' . $norm, 'label' => $cliente_manual, 'source' => 'manual' );
    }

    $customer_id      = (int) $pedido->get_customer_id();
    $contas_internas  = array_values( array_unique( array_merge( array( 1, 3, 4, 5, 4398, 4519, 4542 ), function_exists( 'sunday_obter_ids_l3' ) ? sunday_obter_ids_l3() : array( 6, 3572 ) ) ) );
    $eh_conta_interna = ( $customer_id > 0 ) && (
        in_array( $customer_id, $contas_internas, true )
        || user_can( $customer_id, 'ver_financeiro_loja' )
        || user_can( $customer_id, 'manage_woocommerce' )
    );

    $billing_name = trim( preg_replace( '/\s+/', ' ', (string) $pedido->get_formatted_billing_full_name() ) );
    if ( $customer_id > 0 && ! $eh_conta_interna ) {
        return array(
            'key'    => 'cust:' . $customer_id,
            'label'  => ( $billing_name !== '' ? $billing_name : 'Cliente #' . $customer_id ),
            'source' => 'customer_id',
        );
    }

    if ( $billing_name !== '' ) {
        $norm = mb_strtolower( remove_accents( $billing_name ), 'UTF-8' );
        return array( 'key' => 'billing:' . $norm, 'label' => $billing_name, 'source' => 'billing' );
    }

    return array( 'key' => '', 'label' => 'Sem cliente identificado', 'source' => 'none' );
}

function sunday_verificar_mesmo_cliente_lote( $pedidos_obj ) {
    if ( empty( $pedidos_obj ) || count( $pedidos_obj ) <= 1 ) {
        $lbl = '';
        if ( ! empty( $pedidos_obj ) ) {
            $info = sunday_identificar_cliente_pedido_lote( reset( $pedidos_obj ) );
            $lbl  = $info['label'];
        }
        return array( 'mesmo_cliente' => true, 'cliente_label' => $lbl, 'motivo_bloqueio' => '' );
    }

    $chaves = array();
    $labels = array();
    foreach ( $pedidos_obj as $p ) {
        $info = sunday_identificar_cliente_pedido_lote( $p );
        if ( empty( $info['key'] ) ) {
            return array(
                'mesmo_cliente'   => false,
                'cliente_label'   => '',
                'motivo_bloqueio' => sprintf( 'Pedido #%s não possui cliente identificado.', $p->get_order_number() ),
            );
        }
        $chaves[ $info['key'] ] = true;
        $labels[ $info['key'] ] = $info['label'];
    }

    if ( count( $chaves ) > 1 ) {
        return array(
            'mesmo_cliente'   => false,
            'cliente_label'   => implode( ' / ', array_values( $labels ) ),
            'motivo_bloqueio' => 'Clientes diferentes selecionados (' . implode( ' vs ', array_values( $labels ) ) . ').',
        );
    }

    $primeiro_label = reset( $labels );
    return array( 'mesmo_cliente' => true, 'cliente_label' => $primeiro_label, 'motivo_bloqueio' => '' );
}

function sunday_pode_editar_cliente_manual( $pedido, $usuario = null ) {
    if ( ! $pedido || ! is_a( $pedido, 'WC_Order' ) ) {
        return false;
    }
    if ( ! $usuario ) {
        $usuario = wp_get_current_user();
    }
    if ( ! $usuario || ! $usuario->exists() || ! user_can( $usuario, 'edit_shop_orders' ) ) {
        return false;
    }
    if ( sunday_usuario_eh_apenas_estoque( $usuario ) ) {
        return false;
    }
    if ( ! verificar_permissao_visualizacao_pedido_diaadia( $pedido, $usuario ) ) {
        return false;
    }
    return in_array( $pedido->get_status(), array( 'liberado', 'pago-aguardando-r' ), true );
}

function sunday_atualizar_cliente_manual_pedido( $pedido, $novo_nome, $usuario = null ) {
    if ( ! $pedido || ! is_a( $pedido, 'WC_Order' ) ) {
        return array( 'ok' => false, 'error' => 'Pedido inválido.' );
    }
    if ( ! $usuario ) {
        $usuario = wp_get_current_user();
    }
    $novo_nome = trim( preg_replace( '/\s+/', ' ', sanitize_text_field( (string) $novo_nome ) ) );
    if ( $novo_nome === '' ) {
        return array( 'ok' => false, 'error' => 'O Nome do Cliente (Manual) não pode ficar vazio.' );
    }
    if ( mb_strlen( $novo_nome, 'UTF-8' ) > 120 ) {
        $novo_nome = mb_substr( $novo_nome, 0, 120, 'UTF-8' );
    }

    $pid           = $pedido->get_id();
    $nome_anterior = trim( (string) ( get_post_meta( $pid, '_cliente_manual', true ) ?: $pedido->get_meta( '_cliente_manual' ) ) );

    if ( $novo_nome === $nome_anterior ) {
        return array( 'ok' => true, 'changed' => false, 'anterior' => $nome_anterior, 'novo' => $novo_nome );
    }

    $GLOBALS['sunday_processando_acerto_financeiro'] = true;
    try {
        update_post_meta( $pid, '_cliente_manual', $novo_nome );
        $pedido->update_meta_data( '_cliente_manual', $novo_nome );
        $operador = $usuario->display_name . ' (' . $usuario->user_login . ')';
        $pedido->add_order_note( sprintf(
            '📝 AUDITORIA FINANCEIRA: Nome do Cliente (Manual) alterado de "%s" para "%s" por %s.',
            ( $nome_anterior !== '' ? $nome_anterior : '(vazio)' ),
            $novo_nome,
            $operador
        ) );
        $pedido->save();
    } finally {
        unset( $GLOBALS['sunday_processando_acerto_financeiro'] );
    }

    return array( 'ok' => true, 'changed' => true, 'anterior' => $nome_anterior, 'novo' => $novo_nome );
}

function sunday_renderizar_modal_editar_cliente_manual() {
    ?>
    <!-- MODAL PADRONIZADO: EDITAR NOME DO CLIENTE (MANUAL) -->
    <div id="sunday-modal-editar-cliente" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.62); z-index:999999; align-items:center; justify-content:center; backdrop-filter:blur(2px);">
        <div style="background:#fff; width:92%; max-width:460px; border-radius:12px; box-shadow:0 20px 45px rgba(0,0,0,0.28); overflow:hidden; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;">
            <div style="background:linear-gradient(135deg,#1e3a8a 0%,#0284c7 100%); color:#fff; padding:15px 20px; display:flex; justify-content:space-between; align-items:center;">
                <div style="font-size:15px; font-weight:700;">✏️ Editar Nome do Cliente (Manual) — Pedido #<span id="ce-modal-num"></span></div>
                <button type="button" id="ce-modal-close" style="background:none; border:none; color:#e0f2fe; font-size:20px; cursor:pointer; line-height:1;">&times;</button>
            </div>
            <form method="post" id="form-editar-cliente-manual">
                <?php wp_nonce_field( 'sunday_editar_cliente_manual_action', 'sunday_editar_cliente_nonce' ); ?>
                <input type="hidden" name="sunday_editar_cliente_manual" value="1">
                <input type="hidden" name="cliente_manual_pedido_id" id="ce-modal-pid" value="">
                <div style="padding:18px 20px; color:#1e293b; font-size:13.5px; line-height:1.5;">
                    <label for="ce-modal-nome" style="display:block; font-weight:700; margin-bottom:6px;">Nome do Cliente (Manual):</label>
                    <input type="text" name="novo_cliente_manual" id="ce-modal-nome" required maxlength="120" style="width:100%; padding:8px 10px; font-size:14px; border:1px solid #cbd5e1; border-radius:6px;">
                    <p class="description" style="margin-top:8px; font-size:12px; color:#475569;">
                        🛡️ Apenas o campo <strong>Nome do Cliente (Manual)</strong> será atualizado (no Financeiro e no WooCommerce). Itens, valores e status permanecem travados e a alteração é gravada na auditoria do pedido.
                    </p>
                </div>
                <div style="padding:12px 20px; background:#f8fafc; border-top:1px solid #e2e8f0; display:flex; justify-content:flex-end; gap:10px;">
                    <button type="button" id="ce-modal-cancel" class="button button-large">Voltar</button>
                    <button type="submit" class="button button-primary button-large" style="background:#0284c7; border-color:#0284c7; font-weight:700;">💾 Salvar Nome</button>
                </div>
            </form>
        </div>
    </div>
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const modalCe = document.getElementById('sunday-modal-editar-cliente');
        const inputNome = document.getElementById('ce-modal-nome');
        const inputPid  = document.getElementById('ce-modal-pid');
        const spanNum   = document.getElementById('ce-modal-num');
        if (!modalCe || !inputNome || !inputPid) return;

        document.querySelectorAll('.btn-editar-cliente-manual').forEach(btn => {
            btn.addEventListener('click', function() {
                inputPid.value  = this.getAttribute('data-pid') || '';
                spanNum.innerText = this.getAttribute('data-num') || '';
                inputNome.value = this.getAttribute('data-nome') || '';
                modalCe.style.display = 'flex';
                setTimeout(() => { inputNome.focus(); inputNome.select(); }, 50);
            });
        });
        const fecharCe = () => { modalCe.style.display = 'none'; };
        document.getElementById('ce-modal-close').addEventListener('click', fecharCe);
        document.getElementById('ce-modal-cancel').addEventListener('click', fecharCe);
        modalCe.addEventListener('click', function(e) { if (e.target === modalCe) fecharCe(); });
    });
    </script>
    <?php
}
function sunday_ratear_desconto_lote( $saldos_por_id, $desconto_total ) {
    $resultado = array();
    foreach ( $saldos_por_id as $pid => $s ) {
        $resultado[ $pid ] = 0.0;
    }

    $desconto_cents = (int) round( max( 0.0, (float) $desconto_total ) * 100 );
    if ( $desconto_cents <= 0 || empty( $saldos_por_id ) ) {
        return $resultado;
    }

    $saldos_cents = array();
    $soma_cents   = 0;
    foreach ( $saldos_por_id as $pid => $s ) {
        $sc                  = max( 0, (int) round( (float) $s * 100 ) );
        $saldos_cents[ $pid ] = $sc;
        $soma_cents         += $sc;
    }

    if ( $soma_cents <= 0 ) {
        return $resultado;
    }

    if ( $desconto_cents > $soma_cents ) {
        $desconto_cents = $soma_cents;
    }

    $aloc_cents = array();
    $soma_aloc  = 0;
    foreach ( $saldos_cents as $pid => $sc ) {
        if ( $sc <= 0 ) {
            $aloc_cents[ $pid ] = 0;
            continue;
        }
        $parte              = (int) floor( ( $desconto_cents * $sc ) / $soma_cents );
        $parte              = min( $parte, $sc );
        $aloc_cents[ $pid ] = $parte;
        $soma_aloc         += $parte;
    }

    $restante = $desconto_cents - $soma_aloc;
    if ( $restante > 0 ) {
        $pids_rev = array_reverse( array_keys( $saldos_cents ) );
        while ( $restante > 0 ) {
            $progresso = false;
            foreach ( $pids_rev as $pid ) {
                if ( $restante <= 0 ) {
                    break;
                }
                if ( $aloc_cents[ $pid ] < $saldos_cents[ $pid ] ) {
                    $aloc_cents[ $pid ]++;
                    $restante--;
                    $progresso = true;
                }
            }
            if ( ! $progresso ) {
                break;
            }
        }
    }

    foreach ( $aloc_cents as $pid => $c ) {
        $resultado[ $pid ] = round( $c / 100, 2 );
    }
    return $resultado;
}
/**
 * 14. Renderiza e processa a página de Acerto Financeiro (Múltiplos Pagamentos + Desconto + Frete).
 */

/**
 * Executa handler POST em padrão PRG (Post-Redirect-Get).
 * Retorna true se redirecionou/encerrou ou false se houve erro de validação.
 */
function sunday_executar_handler_prg( callable $fn ) {
    ob_start();
    $redirect_url = $fn();
    $output       = ob_get_clean();

    if ( is_string( $redirect_url ) && $redirect_url !== '' ) {
        if ( ! headers_sent() ) {
            wp_safe_redirect( $redirect_url );
            exit;
        }
        echo '<div class="wrap"><div class="notice notice-success" style="padding:16px;"><p><strong>✅ Operação concluída!</strong> Redirecionando...</p></div></div>';
        echo '<script>window.location.href = ' . wp_json_encode( $redirect_url ) . ';</script>';
        return true;
    }

    if ( $output !== '' ) {
        if ( doing_action( 'admin_init' ) && ! headers_sent() ) {
            set_transient( 'sunday_post_err_' . get_current_user_id(), $output, 60 );
        } else {
            echo $output;
        }
    }
    return false;
}

function sunday_exibir_erro_prg_transient() {
    $key = 'sunday_post_err_' . get_current_user_id();
    $err = get_transient( $key );
    if ( ! empty( $err ) ) {
        delete_transient( $key );
        echo $err;
    }
}

function sunday_processar_post_cancelamento_diaadia( $usuario_atual ) {
    if ( isset( $_POST['cancelar_pedido_total_loja'] ) && check_admin_referer( 'cancelar_pedido_loja_action', 'cancelar_pedido_loja_nonce' ) ) {
        $GLOBALS['sunday_processando_acerto_financeiro'] = true;
        $pid_cancel = intval( $_POST['pedido_id_cancelar'] ?? 0 );
        $motivo_can = sanitize_text_field( wp_unslash( $_POST['motivo_cancelamento_total'] ?? '' ) );
        $p_cancel   = wc_get_order( $pid_cancel );

        if ( ! $p_cancel || ! verificar_permissao_visualizacao_pedido_diaadia( $p_cancel, $usuario_atual ) ) {
            wp_die( '🔒 Bloqueio de Segurança: Sem permissão para cancelar este pedido.', 'Acesso Negado', array( 'response' => 403, 'back_link' => true ) );
        }
        if ( ! in_array( $p_cancel->get_status(), array( 'liberado', 'pago-aguardando-r' ), true ) ) {
            wp_die( '🔒 Apenas pedidos em "Pedido pronto" ou "Pago parcialmente" podem ser cancelados por esta tela.', 'Status Inválido', array( 'response' => 403, 'back_link' => true ) );
        }
        if ( empty( $motivo_can ) ) {
            echo '<div class="wrap"><div class="notice notice-error"><p><strong>Erro:</strong> Informe o motivo do cancelamento total.</p></div></div>';
        } else {
            $op_nome = $usuario_atual->display_name . ' (' . $usuario_atual->user_login . ')';
            // Se o pedido já tinha sinal/pagamento parcial, registra nota de estorno e limpa _transacao_pagamento para o caixa fechar exato
            $pgs_estornar = listar_pagamentos_de_pedido_diaadia( $pid_cancel );
            if ( ! empty( $pgs_estornar ) ) {
                $resumo_estornado = sunday_obter_texto_resumo_pagamentos( $pid_cancel );
                $soma_estornada   = array_sum( array_map( function( $p ) { return isset( $p['valor'] ) ? floatval( $p['valor'] ) : 0.0; }, $pgs_estornar ) );
                delete_post_meta( $pid_cancel, '_transacao_pagamento' );
                $p_cancel->delete_meta_data( '_transacao_pagamento' );
                delete_post_meta( $pid_cancel, '_resumo_pagamentos_sunday' );
                $p_cancel->delete_meta_data( '_resumo_pagamentos_sunday' );
                $p_cancel->set_payment_method_title( '' );
                $p_cancel->add_order_note( sprintf( '💸 ESTORNO DE SINAL (CANCELAMENTO TOTAL): Pagamento anterior de R$ %s (%s) estornado do caixa por %s.', number_format( $soma_estornada, 2, ',', '.' ), $resumo_estornado, $op_nome ) );
            }
            delete_post_meta( $pid_cancel, '_motivo_desconto_venda' );
            $p_cancel->delete_meta_data( '_motivo_desconto_venda' );
            update_post_meta( $pid_cancel, '_motivo_cancelamento_loja', $motivo_can );
            update_post_meta( $pid_cancel, '_devolucao_pendente_estoque', '1' );
            $p_cancel->update_meta_data( '_motivo_cancelamento_loja', $motivo_can );
            $p_cancel->update_meta_data( '_devolucao_pendente_estoque', '1' );
            $p_cancel->set_status( 'cancelado-loja', sprintf( '❌ CANCELAMENTO TOTAL PELA LOJA por %s. Motivo: %s. [Devolver peças ao Estoque]', $op_nome, $motivo_can ) );
            $p_cancel->save();

            $url_can = admin_url( 'admin.php?page=financeiro-loja&filtro_st=todos_status&cancelado_ok=1&pedido_can=' . $pid_cancel );
            return $url_can;
        }
    }
    return null;
}

function sunday_processar_post_acerto_diaadia( $usuario_atual ) {
    if ( isset( $_POST['finalizar_acerto_financeiro'] ) && check_admin_referer( 'acerto_financeiro_action', 'acerto_financeiro_nonce' ) ) {
        $GLOBALS['sunday_processando_acerto_financeiro'] = true;

        $pedido_ids_raw = isset( $_POST['pedido_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['pedido_ids'] ) ) : '';
        $pedido_ids     = array_values( array_unique( array_filter( array_map( 'intval', array_map( 'trim', explode( ',', $pedido_ids_raw ) ) ), function( $v ) { return $v > 0; } ) ) );

        if ( empty( $pedido_ids ) ) {
            echo '<div class="notice notice-error is-dismissible"><p>Erro: Nenhum pedido selecionado.</p></div>';
            return;
        }
        $info_data_fech = sunday_resolver_data_fechamento_post( $usuario_atual );
        if ( is_wp_error( $info_data_fech ) ) {
            echo '<div class="wrap"><div class="notice notice-error is-dismissible"><p><strong>Erro:</strong> ' . esc_html( $info_data_fech->get_error_message() ) . '</p></div></div>';
            return;
        }
        foreach ( $pedido_ids as $pid_check ) {
            $p_check = wc_get_order( $pid_check );
            if ( ! $p_check || ! verificar_permissao_visualizacao_pedido_diaadia( $p_check, $usuario_atual ) ) {
                wp_die( '🔒 Bloqueio de Segurança: Você não tem permissão para realizar acerto em pedido de outra loja.', 'Acesso Negado', array( 'response' => 403, 'back_link' => true ) );
            }
            if ( ! in_array( $p_check->get_status(), array( 'liberado', 'pago-aguardando-r' ), true ) ) {
                wp_die( '🔒 Bloqueio de Segurança: Apenas pedidos com status "Pedido pronto" ou "Pago parcialmente" podem receber acerto financeiro.', 'Status Inválido para Acerto', array( 'response' => 403, 'back_link' => true ) );
            }
        }

        if ( count( $pedido_ids ) === 1 ) {
            $pedido_id = $pedido_ids[0];
            $pedido    = wc_get_order( $pedido_id );

            if ( $pedido ) {
                $descontos_venda       = limpar_valor_moeda_php( $_POST['descontos_venda'] ?? '0' );
                $motivo_desconto       = sanitize_text_field( wp_unslash( $_POST['motivo_desconto_venda'] ?? '' ) );
                $add_frete             = limpar_valor_moeda_php( $_POST['add_frete'] ?? '0' );
                $add_mercadoria_loja   = limpar_valor_moeda_php( $_POST['add_mercadoria_loja'] ?? '0' );
                $desc_mercadoria_loja  = sanitize_text_field( wp_unslash( $_POST['desc_mercadoria_loja'] ?? '' ) );
                $devolucao_itens       = limpar_valor_moeda_php( $_POST['devolucao_itens'] ?? '0' );
                $motivo_devolucao      = sanitize_text_field( wp_unslash( $_POST['motivo_devolucao_itens'] ?? '' ) );
                $houve_ajuste_de_valor = ( $descontos_venda != 0 || $add_mercadoria_loja != 0 || $devolucao_itens != 0 );

                if ( $descontos_venda > 0 && empty( $motivo_desconto ) ) {
                    echo '<div class="wrap"><div class="notice notice-error is-dismissible"><p><strong>Erro:</strong> Ao aplicar um Desconto, é obrigatório informar o motivo do desconto para auditoria.</p></div></div>';
                    return;
                }
                if ( $devolucao_itens > 0 && empty( $motivo_devolucao ) ) {
                    echo '<div class="wrap"><div class="notice notice-error is-dismissible"><p><strong>Erro:</strong> Ao registrar uma Devolução / Cancelamento de Item, é obrigatório informar qual item foi devolvido ou o motivo.</p></div></div>';
                    return;
                }
                $pgs_antes_validacao  = listar_pagamentos_de_pedido_diaadia( $pedido_id );
                $pago_antes_validacao = array_sum( array_map( function( $p ) { return isset( $p['valor'] ) ? floatval( $p['valor'] ) : 0.0; }, $pgs_antes_validacao ) );
                $saldo_antes_valid    = max( 0.0, (float) $pedido->get_total() - $pago_antes_validacao );

                $base_max_abatimento = (float) $pedido->get_total() + $add_mercadoria_loja;
                if ( ( $descontos_venda + $devolucao_itens ) > $base_max_abatimento + 0.01 ) {
                    echo '<div class="wrap"><div class="notice notice-error is-dismissible"><p><strong>Erro:</strong> A soma de Desconto e Devolução não pode ultrapassar o valor total do pedido.</p></div></div>';
                    return;
                }
                $max_desconto_comercial = max( 0.0, $saldo_antes_valid + $add_mercadoria_loja - $devolucao_itens );
                if ( $descontos_venda > $max_desconto_comercial + 0.01 ) {
                    echo '<div class="wrap"><div class="notice notice-error is-dismissible"><p><strong>Erro:</strong> O Desconto Comercial (R$ ' . number_format( $descontos_venda, 2, ',', '.' ) . ') não pode ultrapassar o saldo devedor restante (R$ ' . number_format( $max_desconto_comercial, 2, ',', '.' ) . '). Para reduzir um pedido abaixo do sinal já pago, utilize o campo <em>Devolução / Item Cancelado</em>.</p></div></div>';
                    return;
                }

                $valor_troca_ind   = limpar_valor_moeda_php( $_POST['pagto_troca'] ?? '0' );
                $motivo_troca_ind  = sanitize_text_field( wp_unslash( $_POST['motivo_troca'] ?? '' ) );
                $troca_destino_ind = ( ( $_POST['troca_destino'] ?? 'estoque' ) === 'loja' ) ? 'loja' : 'estoque';
                if ( $valor_troca_ind > 0 && empty( $motivo_troca_ind ) ) {
                    echo '<div class="wrap"><div class="notice notice-error is-dismissible"><p><strong>Erro:</strong> Ao informar uma <strong>Troca de Mercadoria</strong>, é obrigatório descrever a peça ou pedido de origem para auditoria.</p></div></div>';
                    return;
                }

                $pagamentos_recebidos_agora = array(
                    'Troca de Mercadoria' => $valor_troca_ind,
                    'Dinheiro'            => limpar_valor_moeda_php( $_POST['pagto_dinheiro'] ?? '0' ),
                    'Depósito'            => limpar_valor_moeda_php( $_POST['pagto_deposito'] ?? '0' ),
                    'Pix'                 => limpar_valor_moeda_php( $_POST['pagto_pix'] ?? '0' ),
                    'Boleto'              => limpar_valor_moeda_php( $_POST['pagto_boleto'] ?? '0' ),
                    'Crédito'             => limpar_valor_moeda_php( $_POST['pagto_credito'] ?? '0' ),
                    'Débito'              => limpar_valor_moeda_php( $_POST['pagto_debito'] ?? '0' ),
                    'Cheque'              => limpar_valor_moeda_php( $_POST['pagto_cheque'] ?? '0' ),
                );
                $total_pago_agora = array_sum( array_values( $pagamentos_recebidos_agora ) );

                $instituicoes = array(
                    'Depósito' => sanitize_text_field( wp_unslash( $_POST['pagto_deposito_inst'] ?? '' ) ),
                    'Pix'      => '', 'Boleto' => '', 'Crédito' => '', 'Débito' => '', 'Dinheiro' => '', 'Cheque' => '', 'Troca de Mercadoria' => '',
                );

                if ( $pagamentos_recebidos_agora['Depósito'] > 0 && empty( $instituicoes['Depósito'] ) ) {
                    echo '<div class="wrap"><div class="notice notice-error is-dismissible"><p><strong>Erro:</strong> Se o valor do Depósito for maior que zero, você deve selecionar Bradesco ou Itaú como instituição.</p></div></div>';
                    return;
                }

                if ( $houve_ajuste_de_valor ) {
                    $area_p_lbl  = get_post_meta( $pedido_id, '_area_pedido', true ) ?: 'Loja';
                    $nome_ml_fee = 'Mercadoria Retirada da Loja (' . $area_p_lbl . ')' . ( ! empty( $desc_mercadoria_loja ) ? ' - ' . $desc_mercadoria_loja : '' );
                    $nome_dev_fee = 'Devolução / Item Cancelado' . ( ! empty( $motivo_devolucao ) ? ' - ' . $motivo_devolucao : '' );
                    $nome_desc_fee = 'Desconto de Venda' . ( ! empty( $motivo_desconto ) ? ' - ' . $motivo_desconto : '' );
                    $taxas_a_aplicar = array(
                        $nome_desc_fee => -$descontos_venda,
                        $nome_ml_fee   => $add_mercadoria_loja,
                        $nome_dev_fee  => -$devolucao_itens,
                    );

                    foreach ( $taxas_a_aplicar as $nome_taxa => $valor_taxa ) {
                        if ( abs( $valor_taxa ) > 0.0001 ) {
                            $item_taxa = new WC_Order_Item_Fee();
                            $item_taxa->set_name( wp_strip_all_tags( $nome_taxa ) );
                            $item_taxa->set_total( (float) $valor_taxa );
                            $item_taxa->set_tax_status( 'none' );
                            $pedido->add_item( $item_taxa );
                        }
                    }
                    $pedido->calculate_totals( true );
                    $operador_nome = $usuario_atual->display_name . ' (' . $usuario_atual->user_login . ')';
                    if ( $descontos_venda > 0 ) {
                        update_post_meta( $pedido_id, '_motivo_desconto_venda', $motivo_desconto );
                        $pedido->update_meta_data( '_motivo_desconto_venda', $motivo_desconto );
                        $pedido->add_order_note( sprintf( '🏷️ AUDITORIA FINANCEIRA: Desconto de Venda de R$ %s registrado por %s. Motivo: %s.', number_format( $descontos_venda, 2, ',', '.' ), $operador_nome, $motivo_desconto ) );
                    }

                    if ( $add_mercadoria_loja > 0 ) {
                        $ml_anterior = sunday_obter_valor_mercadoria_loja( $pedido_id );
                        $ml_novo     = $ml_anterior + $add_mercadoria_loja;
                        update_post_meta( $pedido_id, '_valor_mercadoria_loja', $ml_novo );
                        $pedido->update_meta_data( '_valor_mercadoria_loja', $ml_novo );
                        $obs_ml = ! empty( $desc_mercadoria_loja ) ? ' (Peças: ' . $desc_mercadoria_loja . ')' : '';
                        $pedido->add_order_note( sprintf( '🏪 AUDITORIA FINANCEIRA: Mercadoria Retirada Direto da Loja (%s) de %s registrada por %s%s. (Não altera Estoque Central)', $area_p_lbl, wc_price( $add_mercadoria_loja ), $operador_nome, $obs_ml ) );
                    }
                    if ( $devolucao_itens > 0 ) {
                        $dev_ant = sunday_obter_valor_devolucao_itens( $pedido_id );
                        $dev_nov = $dev_ant + $devolucao_itens;
                        update_post_meta( $pedido_id, '_valor_devolucao_itens', $dev_nov );
                        update_post_meta( $pedido_id, '_motivo_devolucao_itens', $motivo_devolucao );
                        update_post_meta( $pedido_id, '_devolucao_pendente_estoque', '1' );
                        $pedido->update_meta_data( '_valor_devolucao_itens', $dev_nov );
                        $pedido->update_meta_data( '_motivo_devolucao_itens', $motivo_devolucao );
                        $pedido->update_meta_data( '_devolucao_pendente_estoque', '1' );
                        $pedido->add_order_note( sprintf( '↩️ AUDITORIA DEVOLUÇÃO: Item(ns) devolvido(s) no valor de %s registrado por %s. Peças/Motivo: %s. [Aguardando conferência do Estoque]', wc_price( $devolucao_itens ), $operador_nome, $motivo_devolucao ) );
                    }
                }

                // Grava apenas até o saldo devedor líquido (se houver troco, registra o troco apenas na nota de auditoria sem inflar Já Recebido)
                $total_a_pagar_final = (float) $pedido->get_total();
                $pgs_antes_acerto    = listar_pagamentos_de_pedido_diaadia( $pedido_id );
                $pago_antes_acerto   = array_sum( array_map( function( $p ) { return isset( $p['valor'] ) ? floatval( $p['valor'] ) : 0.0; }, $pgs_antes_acerto ) );
                $troco_individual    = 0.0;

                // CENÁRIO P1-5: Se o cliente já havia pago um sinal maior que o novo total do pedido (devido a devoluções de itens),
                // ajusta as parcelas existentes para o teto do novo total do pedido e registra o estorno/devolução de dinheiro ao cliente.
                if ( $devolucao_itens > 0 && $pago_antes_acerto > $total_a_pagar_final + 0.005 ) {
                    $diferenca_estornar = round( $pago_antes_acerto - $total_a_pagar_final, 2 );
                    $alocar_restante    = $total_a_pagar_final;

                    delete_post_meta( $pedido_id, '_transacao_pagamento' );
                    $pedido->delete_meta_data( '_transacao_pagamento' );
                    foreach ( $pgs_antes_acerto as $pg_ant ) {
                        $v_ant = floatval( $pg_ant['valor'] ?? 0 );
                        if ( $v_ant <= 0 ) continue;
                        $v_manter = min( $v_ant, $alocar_restante );
                        if ( $v_manter > 0 ) {
                            $nova_trans = $pg_ant;
                            $nova_trans['valor'] = $v_manter;
                            add_post_meta( $pedido_id, '_transacao_pagamento', $nova_trans, false );
                            $pedido->add_meta_data( '_transacao_pagamento', $nova_trans, false );
                            $alocar_restante = max( 0.0, round( $alocar_restante - $v_manter, 2 ) );
                        }
                    }

                    $estorno_anterior  = floatval( get_post_meta( $pedido_id, '_valor_estorno_sinal_devolucao', true ) );
                    $estorno_acumulado = round( $estorno_anterior + $diferenca_estornar, 2 );
                    update_post_meta( $pedido_id, '_valor_estorno_sinal_devolucao', $estorno_acumulado );
                    $pedido->update_meta_data( '_valor_estorno_sinal_devolucao', $estorno_acumulado );
                    $pedido->add_order_note( sprintf(
                        '💸 ESTORNO DE SINAL POR DEVOLUÇÃO (%s): O cliente havia pago R$ %s de sinal anteriormente. Com a devolução de peças, o valor final do pedido reduziu para R$ %s. O caixa devolveu R$ %s em dinheiro/estorno ao cliente no balcão.',
                        $operador_nome,
                        number_format( $pago_antes_acerto, 2, ',', '.' ),
                        number_format( $total_a_pagar_final, 2, ',', '.' ),
                        number_format( $diferenca_estornar, 2, ',', '.' )
                    ) );

                    $pago_antes_acerto = $total_a_pagar_final;
                }

                                if ( $add_frete > 0 ) {
                    $operador_frete = $usuario_atual->display_name . ' (' . $usuario_atual->user_login . ')';
                    $fa_anterior    = sunday_obter_frete_apartado( $pedido_id );
                    $fa_novo        = round( $fa_anterior + $add_frete, 2 );
                    update_post_meta( $pedido_id, '_frete_apartado_sunday', $fa_novo );
                    $pedido->update_meta_data( '_frete_apartado_sunday', $fa_novo );
                    $pedido->add_order_note( sprintf( '🚚 FRETE À PARTE (não cobrado na baixa do pedido): %s informado por %s.', wc_price( $add_frete ), $operador_frete ) );
                }

                $saldo_restante_ped  = max( 0.0, round( $total_a_pagar_final - $pago_antes_acerto, 2 ) );

                if ( $total_pago_agora > 0 ) {
                    $operador_nome_tr  = $usuario_atual->display_name . ' (' . $usuario_atual->user_login . ')';
                    $troca_alocada_ind = 0.0;
                    foreach ( $pagamentos_recebidos_agora as $forma => $valor ) {
                        if ( $valor > 0 ) {
                            $instituicao  = $instituicoes[ $forma ] ?? '';
                            $valor_gravar = round( min( $valor, $saldo_restante_ped ), 2 );
                            $excesso      = max( 0.0, round( $valor - $valor_gravar, 2 ) );
                            $troco_individual = round( $troco_individual + $excesso, 2 );
                            if ( $valor_gravar > 0 ) {
                                registrar_pagamento_para_pedido_diaadia( $pedido_id, $valor_gravar, $forma, $instituicao, '', $info_data_fech['utc_dt'] );
                                if ( $forma === 'Troca de Mercadoria' ) {
                                    $troca_alocada_ind = round( $troca_alocada_ind + $valor_gravar, 2 );
                                }
                                $saldo_restante_ped = max( 0.0, round( $saldo_restante_ped - $valor_gravar, 2 ) );
                            }
                        }
                    }
                    if ( $troca_alocada_ind > 0.005 ) {
                        update_post_meta( $pedido_id, '_motivo_troca_mercadoria', $motivo_troca_ind );
                        update_post_meta( $pedido_id, '_troca_destino', $troca_destino_ind );
                        $pedido->update_meta_data( '_motivo_troca_mercadoria', $motivo_troca_ind );
                        $pedido->update_meta_data( '_troca_destino', $troca_destino_ind );
                        if ( $troca_destino_ind === 'estoque' ) {
                            update_post_meta( $pedido_id, '_troca_pendente_estoque', '1' );
                            $pedido->update_meta_data( '_troca_pendente_estoque', '1' );
                            $pedido->add_order_note( sprintf( '🔄 TROCA DE MERCADORIA (ESTOQUE): Crédito de R$ %s registrado por %s. Peça/Origem: %s. [Aguardando conferência física no Estoque]', number_format( $troca_alocada_ind, 2, ',', '.' ), $operador_nome_tr, $motivo_troca_ind ) );
                        } else {
                            $pedido->add_order_note( sprintf( '🔄 TROCA DE MERCADORIA (LOJA): Crédito de R$ %s registrado por %s. Peça/Origem: %s. [Troca pela Loja — Estoque ciente]', number_format( $troca_alocada_ind, 2, ',', '.' ), $operador_nome_tr, $motivo_troca_ind ) );
                        }
                    }
                }

                delete_post_meta( $pedido_id, '_pedido_lider_acerto' );
                $pedido->delete_meta_data( '_pedido_lider_acerto' );

                // Processa comprovantes / extratos anexados (se houver)
                sunday_processar_upload_comprovantes( $pedido_id, 'comprovantes_pagamento' );

                sunday_atualizar_resumo_pagamento_bling( $pedido );

                $pagamentos_historico_atualizado = listar_pagamentos_de_pedido_diaadia( $pedido_id );
                $total_pago_historico            = array_sum( array_map( function( $p ) { return isset( $p['valor'] ) ? floatval( $p['valor'] ) : 0; }, $pagamentos_historico_atualizado ) );
                $saldo_devedor_final             = $total_a_pagar_final - $total_pago_historico;

                $status_parcial = 'pago-aguardando-r';

                if ( $saldo_devedor_final <= 0.01 ) {
                    $pedido->set_status( 'completed', 'Pagamento concluído via painel financeiro.' );
                    $pedido->set_date_completed( $info_data_fech['local_dt'] );
                    if ( ! empty( $info_data_fech['retroativa'] ) ) {
                        $pedido->add_order_note( sprintf( '📅 Data do fechamento / recebimento informada pelo caixa: %s (lançado em %s).', date_i18n( 'd/m/Y', strtotime( $info_data_fech['data_ymd'] ) ), current_time( 'd/m/Y H:i' ) ) );
                    }
                    if ( $troco_individual > 0.01 ) {
                        $pedido->add_order_note( 'Transação com troco de R$ ' . number_format( $troco_individual, 2, ',', '.' ) . ' devolvido ao cliente (não somado ao faturamento).' );
                    }
                } else {
                    if ( $total_pago_historico > 0.005 ) {
                        $nota_parcial = 'Pagamento parcial realizado. Novo saldo devedor: ' . wc_price( $saldo_devedor_final );
                        $pedido->set_status( $status_parcial, $nota_parcial );
                    } else {
                        // Nenhum valor pago ainda (apenas ajuste de frete/mercadoria da loja/devolução): mantém 'liberado' (Pedido pronto)
                        $pedido->set_status( 'liberado' );
                        $pedido->add_order_note( 'Ajuste de pedido realizado no caixa sem entrada de pagamento. Saldo devedor total em aberto: ' . wc_price( $saldo_devedor_final ) );
                    }
                }

                $pedido->save();
            }

        } else {
            $pedido_lider_id  = $pedido_ids[0];
            $pedido_lider_obj = wc_get_order( $pedido_lider_id );

            if ( ! $pedido_lider_obj ) {
                echo '<div class="notice notice-error is-dismissible"><p>Erro: O Pedido-Líder (#' . esc_html( $pedido_lider_id ) . ') não pôde ser carregado.</p></div>';
                return;
            }

            $valor_troca_lote   = limpar_valor_moeda_php( $_POST['pagto_troca'] ?? '0' );
            $motivo_troca_lote  = sanitize_text_field( wp_unslash( $_POST['motivo_troca'] ?? '' ) );
            $troca_destino_lote = ( ( $_POST['troca_destino'] ?? 'estoque' ) === 'loja' ) ? 'loja' : 'estoque';

            $pagamentos_recebidos_agora = array(
                'Troca de Mercadoria' => $valor_troca_lote,
                'Dinheiro'            => limpar_valor_moeda_php( $_POST['pagto_dinheiro'] ?? '0' ),
                'Depósito'            => limpar_valor_moeda_php( $_POST['pagto_deposito'] ?? '0' ),
                'Pix'                 => limpar_valor_moeda_php( $_POST['pagto_pix'] ?? '0' ),
                'Boleto'              => limpar_valor_moeda_php( $_POST['pagto_boleto'] ?? '0' ),
                'Crédito'             => limpar_valor_moeda_php( $_POST['pagto_credito'] ?? '0' ),
                'Débito'              => limpar_valor_moeda_php( $_POST['pagto_debito'] ?? '0' ),
                'Cheque'              => limpar_valor_moeda_php( $_POST['pagto_cheque'] ?? '0' ),
            );
            $total_pago_agora = array_sum( array_values( $pagamentos_recebidos_agora ) );

            $instituicao_deposito = sanitize_text_field( wp_unslash( $_POST['pagto_deposito_inst'] ?? '' ) );
            if ( $pagamentos_recebidos_agora['Depósito'] > 0 && empty( $instituicao_deposito ) ) {
                echo '<div class="wrap"><div class="notice notice-error is-dismissible"><p><strong>Erro:</strong> Se o valor do Depósito for maior que zero, você deve selecionar Bradesco ou Itaú como instituição.</p></div></div>';
                return;
            }

            $pedidos_validos = array();
            $saldos_lote     = array();
            $saldo_total_lote = 0.0;
            foreach ( $pedido_ids as $pid ) {
                $p_obj = wc_get_order( $pid );
                if ( $p_obj ) {
                    $pedidos_validos[]   = $p_obj;
                    $pgs_ant             = listar_pagamentos_de_pedido_diaadia( $pid );
                    $pago_ant            = array_sum( array_map( function( $p ) { return isset( $p['valor'] ) ? floatval( $p['valor'] ) : 0.0; }, $pgs_ant ) );
                    $s_ped               = max( 0.0, round( (float) $p_obj->get_total() - $pago_ant, 2 ) );
                    $saldos_lote[ $pid ] = $s_ped;
                    $saldo_total_lote    = round( $saldo_total_lote + $s_ped, 2 );
                }
            }

            if ( $valor_troca_lote > 0.005 ) {
                $verif_cli_troca_lote = sunday_verificar_mesmo_cliente_lote( $pedidos_validos );
                if ( empty( $verif_cli_troca_lote['mesmo_cliente'] ) ) {
                    echo '<div class="wrap"><div class="notice notice-error is-dismissible"><p><strong>🔒 Bloqueio de Segurança:</strong> Troca de Mercadoria em lote é permitida apenas quando todos os pedidos pertencem ao <strong>mesmo cliente</strong> (' . esc_html( $verif_cli_troca_lote['motivo_bloqueio'] ) . ').</p></div></div>';
                    return;
                }
                if ( empty( $motivo_troca_lote ) ) {
                    echo '<div class="wrap"><div class="notice notice-error is-dismissible"><p><strong>Erro:</strong> Ao informar uma <strong>Troca de Mercadoria</strong> no lote, é obrigatório descrever a(s) peça(s) ou pedido de origem.</p></div></div>';
                    return;
                }
            }

            $desconto_lote        = limpar_valor_moeda_php( $_POST['descontos_venda'] ?? '0' );
            $motivo_desconto_lote = sanitize_text_field( wp_unslash( $_POST['motivo_desconto_venda'] ?? '' ) );
            $rateio_descontos     = array();

            if ( $desconto_lote > 0.005 ) {
                $verif_cliente_lote = sunday_verificar_mesmo_cliente_lote( $pedidos_validos );
                if ( empty( $verif_cliente_lote['mesmo_cliente'] ) ) {
                    echo '<div class="wrap"><div class="notice notice-error is-dismissible"><p><strong>🔒 Bloqueio de Segurança:</strong> Desconto em lote é permitido apenas quando todos os pedidos pertencem ao <strong>mesmo cliente</strong> (' . esc_html( $verif_cliente_lote['motivo_bloqueio'] ) . ').</p></div></div>';
                    return;
                }
                if ( empty( $motivo_desconto_lote ) ) {
                    echo '<div class="wrap"><div class="notice notice-error is-dismissible"><p><strong>Erro:</strong> Informe o Motivo do Desconto para aplicar desconto no lote.</p></div></div>';
                    return;
                }
                if ( $desconto_lote > $saldo_total_lote + 0.005 ) {
                    echo '<div class="wrap"><div class="notice notice-error is-dismissible"><p><strong>Erro:</strong> O Desconto em Lote (R$ ' . number_format( $desconto_lote, 2, ',', '.' ) . ') não pode ultrapassar o saldo devedor total do lote (R$ ' . number_format( $saldo_total_lote, 2, ',', '.' ) . ').</p></div></div>';
                    return;
                }
                $rateio_descontos = sunday_ratear_desconto_lote( $saldos_lote, $desconto_lote );
            }

            $saldo_liquido_lote = max( 0.0, round( $saldo_total_lote - $desconto_lote, 2 ) );
            if ( $total_pago_agora <= 0.005 && $saldo_liquido_lote > 0.01 ) {
                echo '<div class="wrap"><div class="notice notice-error is-dismissible"><p><strong>Erro:</strong> Para realizar o acerto em lote, informe pelo menos uma forma de pagamento com valor maior que R$ 0,00.</p></div></div>';
                return;
            }

            // Monta fila de parcelas recebidas para ratear exatamente entre cada pedido do lote (R$ 0,00 de divergência em Painel, Excel, PDF e Bling)
            $fila_pagamentos = array();
            foreach ( $pagamentos_recebidos_agora as $forma => $valor ) {
                if ( $valor > 0 ) {
                    $fila_pagamentos[] = array(
                        'forma' => $forma,
                        'valor' => (float) $valor,
                        'inst'  => ( $forma === 'Depósito' ) ? $instituicao_deposito : '',
                    );
                }
            }

            $ids_formatados = '#' . implode( ', #', array_map( function( $p ) { return $p->get_order_number(); }, $pedidos_validos ) );
            $operador_lote  = $usuario_atual->display_name . ' (' . $usuario_atual->user_login . ')';

            $idx_fila = 0;
            foreach ( $pedidos_validos as $idx_ped => $pedido_lote ) {
                $pid_lote       = $pedido_lote->get_id();
                $desc_ped       = isset( $rateio_descontos[ $pid_lote ] ) ? (float) $rateio_descontos[ $pid_lote ] : 0.0;

                if ( $desc_ped > 0.005 ) {
                    $item_taxa_lote = new WC_Order_Item_Fee();
                    $item_taxa_lote->set_name( wp_strip_all_tags( 'Desconto de Venda - ' . $motivo_desconto_lote ) );
                    $item_taxa_lote->set_total( -$desc_ped );
                    $item_taxa_lote->set_tax_status( 'none' );
                    $pedido_lote->add_item( $item_taxa_lote );
                    $pedido_lote->calculate_totals( true );
                    update_post_meta( $pid_lote, '_motivo_desconto_venda', $motivo_desconto_lote );
                    $pedido_lote->update_meta_data( '_motivo_desconto_venda', $motivo_desconto_lote );
                    $pedido_lote->add_order_note( sprintf(
                        '🏷️ AUDITORIA FINANCEIRA (LOTE %s): Rateio de Desconto de Venda de R$ %s (total lote: R$ %s) registrado por %s. Motivo: %s.',
                        $ids_formatados,
                        number_format( $desc_ped, 2, ',', '.' ),
                        number_format( $desconto_lote, 2, ',', '.' ),
                        $operador_lote,
                        $motivo_desconto_lote
                    ) );
                }

                $total_ped      = (float) $pedido_lote->get_total();
                $pgs_anteriores = listar_pagamentos_de_pedido_diaadia( $pid_lote );
                $ja_pago_antes  = array_sum( array_map( function( $p ) { return isset( $p['valor'] ) ? floatval( $p['valor'] ) : 0.0; }, $pgs_anteriores ) );
                $saldo_ped         = max( 0.0, round( $total_ped - $ja_pago_antes, 2 ) );
                $alocado_agora     = 0.0;
                $troca_alocada_ped = 0.0;

                while ( $saldo_ped > 0.005 && isset( $fila_pagamentos[ $idx_fila ] ) ) {
                    $disponivel = (float) $fila_pagamentos[ $idx_fila ]['valor'];
                    if ( $disponivel <= 0.005 ) {
                        $idx_fila++;
                        continue;
                    }
                    $alocar = round( min( $saldo_ped, $disponivel ), 2 );
                    if ( $alocar > 0 ) {
                        registrar_pagamento_para_pedido_diaadia(
                            $pid_lote,
                            $alocar,
                            $fila_pagamentos[ $idx_fila ]['forma'],
                            $fila_pagamentos[ $idx_fila ]['inst'],
                            '',
                            $info_data_fech['utc_dt']
                        );
                        if ( $fila_pagamentos[ $idx_fila ]['forma'] === 'Troca de Mercadoria' ) {
                            $troca_alocada_ped = round( $troca_alocada_ped + $alocar, 2 );
                        }
                        $alocado_agora                         = round( $alocado_agora + $alocar, 2 );
                        $saldo_ped                             = max( 0.0, round( $saldo_ped - $alocar, 2 ) );
                        $fila_pagamentos[ $idx_fila ]['valor'] = max( 0.0, round( $disponivel - $alocar, 2 ) );
                    }
                    if ( $fila_pagamentos[ $idx_fila ]['valor'] <= 0.005 ) {
                        $idx_fila++;
                    }
                }

                delete_post_meta( $pid_lote, '_pedido_lider_acerto' );
                $pedido_lote->delete_meta_data( '_pedido_lider_acerto' );
                if ( $idx_ped === 0 ) {
                    sunday_processar_upload_comprovantes( $pid_lote, 'comprovantes_pagamento' );
                } else {
                    // P1-7: Vincula os mesmos comprovantes já salvos no pedido líder aos demais pedidos do lote (1 único arquivo / 1 Inode)
                    $comps_lider = sunday_listar_comprovantes_pedido( $pedidos_validos[0]->get_id() );
                    if ( ! empty( $comps_lider ) ) {
                        delete_post_meta( $pid_lote, '_comprovante_pagamento_sunday' );
                        $pedido_lote->delete_meta_data( '_comprovante_pagamento_sunday' );
                        foreach ( $comps_lider as $c_item ) {
                            add_post_meta( $pid_lote, '_comprovante_pagamento_sunday', $c_item, false );
                            $pedido_lote->add_meta_data( '_comprovante_pagamento_sunday', $c_item, false );
                        }
                    }
                }
                if ( $troca_alocada_ped > 0.005 ) {
                    update_post_meta( $pid_lote, '_motivo_troca_mercadoria', $motivo_troca_lote );
                    update_post_meta( $pid_lote, '_troca_destino', $troca_destino_lote );
                    $pedido_lote->update_meta_data( '_motivo_troca_mercadoria', $motivo_troca_lote );
                    $pedido_lote->update_meta_data( '_troca_destino', $troca_destino_lote );
                    if ( empty( $nota_troca_lote_gravada ) ) {
                        $nota_troca_lote_gravada = true;
                        if ( $troca_destino_lote === 'estoque' ) {
                            update_post_meta( $pid_lote, '_troca_pendente_estoque', '1' );
                            $pedido_lote->update_meta_data( '_troca_pendente_estoque', '1' );
                            $pedido_lote->add_order_note( sprintf( '🔄 TROCA DE MERCADORIA EM LOTE (%s — ESTOQUE): Crédito de R$ %s registrado por %s. Peça(s): %s. [Aguardando conferência física no Estoque]', $ids_formatados, number_format( $troca_alocada_ped, 2, ',', '.' ), $operador_lote, $motivo_troca_lote ) );
                        } else {
                            $pedido_lote->add_order_note( sprintf( '🔄 TROCA DE MERCADORIA EM LOTE (%s — LOJA): Crédito de R$ %s registrado por %s. Peça(s): %s. [Troca pela Loja — Estoque ciente]', $ids_formatados, number_format( $troca_alocada_ped, 2, ',', '.' ), $operador_lote, $motivo_troca_lote ) );
                        }
                    }
                }
                sunday_atualizar_resumo_pagamento_bling( $pedido_lote );

                if ( $alocado_agora > 0 ) {
                    $pedido_lote->add_order_note( sprintf(
                        'ACERTO EM LOTE (%s): Alocado R$ %s neste pedido (total recebido no lote: R$ %s).',
                        $ids_formatados,
                        number_format( $alocado_agora, 2, ',', '.' ),
                        number_format( $total_pago_agora, 2, ',', '.' )
                    ) );
                }

                if ( $saldo_ped <= 0.01 ) {
                    $pedido_lote->set_status( 'completed', 'Pagamento concluído via acerto em lote.' );
                    $pedido_lote->set_date_completed( $info_data_fech['local_dt'] );
                    if ( ! empty( $info_data_fech['retroativa'] ) ) {
                        $pedido_lote->add_order_note( sprintf( '📅 Data do fechamento em lote informada pelo caixa: %s (lançado em %s).', date_i18n( 'd/m/Y', strtotime( $info_data_fech['data_ymd'] ) ), current_time( 'd/m/Y H:i' ) ) );
                    }
                } elseif ( $alocado_agora > 0 || $ja_pago_antes > 0 ) {
                    $pedido_lote->set_status( 'pago-aguardando-r', 'Pagamento parcial recebido via acerto em lote. Novo saldo: R$ ' . number_format( $saldo_ped, 2, ',', '.' ) );
                }
                $pedido_lote->save();
            }

            // Se sobrou troco após quitar 100% de todos os pedidos do lote, registra apenas na nota de auditoria sem inflar Já Recebido
            $troco_lote = 0.0;
            while ( isset( $fila_pagamentos[ $idx_fila ] ) ) {
                $troco_lote += (float) $fila_pagamentos[ $idx_fila ]['valor'];
                $idx_fila++;
            }
            if ( $troco_lote > 0.01 && ! empty( $pedidos_validos ) ) {
                $ultimo_ped = end( $pedidos_validos );
                $ultimo_ped->add_order_note( sprintf( 'ACERTO EM LOTE: Troco de R$ %s devolvido ao cliente (não somado ao faturamento).', number_format( $troco_lote, 2, ',', '.' ) ) );
                $ultimo_ped->save();
            }
        }

        $url_redirecionamento = admin_url( 'admin.php?page=financeiro-loja&filtro_st=todos_status&acerto=sucesso&pedidos_ok=' . rawurlencode( implode( ',', $pedido_ids ) ) );
        return $url_redirecionamento;
    }
    return null;
}

function sunday_processar_post_venda_direta_diaadia( $usuario_atual ) {
    if ( isset( $_POST['salvar_venda_direta_loja'] ) && check_admin_referer( 'venda_direta_loja_action', 'venda_direta_loja_nonce' ) ) {
        $GLOBALS['sunday_processando_acerto_financeiro'] = true;
        $visao_global  = sunday_usuario_tem_visao_global_financeiro( $usuario_atual );
        $area_restrita = sunday_obter_area_restrita_usuario( $usuario_atual );

        $cliente_nome   = sanitize_text_field( wp_unslash( $_POST['cliente_nome'] ?? '' ) );
        $vendedor_nome  = sanitize_text_field( wp_unslash( $_POST['vendedor_nome'] ?? '' ) );
        $area_escolhida = $visao_global ? sanitize_text_field( wp_unslash( $_POST['area_venda'] ?? 'L1' ) ) : $area_restrita;
        $desc_pecas     = sanitize_text_field( wp_unslash( $_POST['desc_pecas'] ?? '' ) );

        $valor_mercadoria = limpar_valor_moeda_php( $_POST['valor_mercadoria_direta'] ?? '0' );
        $desconto_val     = limpar_valor_moeda_php( $_POST['desconto_direta'] ?? '0' );
        $motivo_desc_vd   = sanitize_text_field( wp_unslash( $_POST['motivo_desconto_direta'] ?? '' ) );
        $frete_val        = limpar_valor_moeda_php( $_POST['frete_direta'] ?? '0' );

        $info_data_vd = sunday_resolver_data_fechamento_post( $usuario_atual );
        if ( is_wp_error( $info_data_vd ) ) {
            echo '<div class="wrap"><div class="notice notice-error"><p><strong>Erro:</strong> ' . esc_html( $info_data_vd->get_error_message() ) . '</p></div></div>';
        } elseif ( $valor_mercadoria <= 0 ) {
            echo '<div class="wrap"><div class="notice notice-error"><p><strong>Erro:</strong> Informe um valor maior que R$ 0,00 para a mercadoria retirada da loja.</p></div></div>';
        } elseif ( $desconto_val > 0 && empty( $motivo_desc_vd ) ) {
            echo '<div class="wrap"><div class="notice notice-error"><p><strong>Erro:</strong> Ao aplicar um Desconto na Venda Direta, é obrigatório informar o motivo do desconto para auditoria.</p></div></div>';
        } elseif ( $desconto_val > $valor_mercadoria + 0.01 ) {
            echo '<div class="wrap"><div class="notice notice-error"><p><strong>Erro:</strong> O Desconto não pode ser maior que o valor da mercadoria.</p></div></div>';
        } else {
            $valor_troca_vd   = limpar_valor_moeda_php( $_POST['pagto_troca'] ?? '0' );
            $motivo_troca_vd  = sanitize_text_field( wp_unslash( $_POST['motivo_troca'] ?? '' ) );
            $troca_destino_vd = ( ( $_POST['troca_destino'] ?? 'loja' ) === 'estoque' ) ? 'estoque' : 'loja';

            $pagamentos = array(
                'Troca de Mercadoria' => $valor_troca_vd,
                'Dinheiro'            => limpar_valor_moeda_php( $_POST['pagto_dinheiro'] ?? '0' ),
                'Crédito'             => limpar_valor_moeda_php( $_POST['pagto_credito'] ?? '0' ),
                'Débito'              => limpar_valor_moeda_php( $_POST['pagto_debito'] ?? '0' ),
                'Pix'                 => limpar_valor_moeda_php( $_POST['pagto_pix'] ?? '0' ),
                'Boleto'              => limpar_valor_moeda_php( $_POST['pagto_boleto'] ?? '0' ),
                'Depósito'            => limpar_valor_moeda_php( $_POST['pagto_deposito'] ?? '0' ),
                'Cheque'              => limpar_valor_moeda_php( $_POST['pagto_cheque'] ?? '0' ),
            );
            $inst_deposito = sanitize_text_field( wp_unslash( $_POST['pagto_deposito_inst'] ?? '' ) );

            if ( $valor_troca_vd > 0 && empty( $motivo_troca_vd ) ) {
                echo '<div class="notice notice-error"><p><strong>Erro:</strong> Ao informar uma <strong>Troca de Mercadoria</strong>, é obrigatório descrever a peça ou pedido de origem.</p></div>';
            } elseif ( $pagamentos['Depósito'] > 0 && empty( $inst_deposito ) ) {
                echo '<div class="wrap"><div class="notice notice-error"><p><strong>Erro:</strong> Se houver Depósito, selecione Bradesco ou Itaú.</p></div></div>';
            } else {
                // Cria pedido oficial no WooCommerce (HPOS) SEM descontar do Estoque Central
                $order = wc_create_order();
                $order->set_billing_first_name( $cliente_nome ?: 'Cliente Balcão (' . $area_escolhida . ')' );

                // Adiciona a linha financeira de Mercadoria Retirada da Loja
                $fee_merc = new WC_Order_Item_Fee();
                $fee_merc->set_name( 'Mercadoria Retirada da Loja (' . $area_escolhida . ')' . ( ! empty( $desc_pecas ) ? ' - ' . $desc_pecas : '' ) );
                $fee_merc->set_total( (float) $valor_mercadoria );
                $fee_merc->set_tax_status( 'none' );
                $order->add_item( $fee_merc );

                $desconto_val = min( $desconto_val, round( $valor_mercadoria, 2 ) );
                if ( $desconto_val > 0 ) {
                    $fee_desc = new WC_Order_Item_Fee();
                    $fee_desc->set_name( 'Desconto de Venda' . ( ! empty( $motivo_desc_vd ) ? ' - ' . $motivo_desc_vd : '' ) );
                    $fee_desc->set_total( (float) -$desconto_val );
                    $fee_desc->set_tax_status( 'none' );
                    $order->add_item( $fee_desc );
                }
                if ( $frete_val > 0 ) {
                    $order->update_meta_data( '_frete_apartado_sunday', round( $frete_val, 2 ) );
                    $order->add_order_note( sprintf( '🚚 FRETE À PARTE (não cobrado na baixa da Venda Direta): %s informado por %s.', wc_price( $frete_val ), $usuario_atual->display_name ) );
                }

                $order->calculate_totals( true );
                $order->save();
                $oid = $order->get_id();

                // Grava metadados de identificação de origem = Loja Direta (dual-write postmeta + HPOS)
                $cli_final  = $cliente_nome ?: 'Cliente Balcão (' . $area_escolhida . ')';
                $vend_final = $vendedor_nome ?: $usuario_atual->display_name;
                $est_final  = 'PRÓPRIA LOJA (' . $area_escolhida . ')';
                update_post_meta( $oid, '_area_pedido', $area_escolhida );
                if ( $frete_val > 0 ) { update_post_meta( $oid, '_frete_apartado_sunday', round( $frete_val, 2 ) ); }
                update_post_meta( $oid, '_cliente_manual', $cli_final );
                update_post_meta( $oid, '_vendedor_pedido', $vend_final );
                update_post_meta( $oid, '_estoque_pedido', $est_final );
                update_post_meta( $oid, '_origem_venda', 'loja_direta' );
                update_post_meta( $oid, '_valor_mercadoria_loja', $valor_mercadoria );
                $order->update_meta_data( '_area_pedido', $area_escolhida );
                $order->update_meta_data( '_cliente_manual', $cli_final );
                $order->update_meta_data( '_vendedor_pedido', $vend_final );
                $order->update_meta_data( '_estoque_pedido', $est_final );
                $order->update_meta_data( '_origem_venda', 'loja_direta' );
                $order->update_meta_data( '_valor_mercadoria_loja', $valor_mercadoria );

                $operador_nome = $usuario_atual->display_name . ' (' . $usuario_atual->user_login . ')';
                $order->add_order_note( sprintf( '🏪 VENDA DIRETA DA LOJA (%s): Mercadoria retirada da prateleira física da loja no valor de %s por %s. (Não desconta Estoque Central)', $area_escolhida, wc_price( $valor_mercadoria ), $operador_nome ) );
                if ( $desconto_val > 0 ) {
                    update_post_meta( $oid, '_motivo_desconto_venda', $motivo_desc_vd );
                    $order->update_meta_data( '_motivo_desconto_venda', $motivo_desc_vd );
                    $order->add_order_note( sprintf( '🏷️ AUDITORIA FINANCEIRA: Desconto de Venda de R$ %s registrado por %s. Motivo: %s.', number_format( $desconto_val, 2, ',', '.' ), $operador_nome, $motivo_desc_vd ) );
                }

                // Registra as formas de pagamento (Troca alocada primeiro; eventual troco fica apenas na nota de auditoria)
                $total_final      = (float) $order->get_total();
                $restante_vd      = max( 0.0, round( $total_final, 2 ) );
                $total_pago       = 0.0;
                $troco_vd         = 0.0;
                $troca_alocada_vd = 0.0;
                foreach ( $pagamentos as $forma => $val ) {
                    if ( $val > 0 ) {
                        $inst       = ( $forma === 'Depósito' ) ? $inst_deposito : '';
                        $val_gravar = round( min( $val, $restante_vd ), 2 );
                        $excesso_vd = max( 0.0, round( $val - $val_gravar, 2 ) );
                        $troco_vd   = round( $troco_vd + $excesso_vd, 2 );
                        if ( $val_gravar > 0 ) {
                            registrar_pagamento_para_pedido_diaadia( $oid, $val_gravar, $forma, $inst, '', $info_data_vd['utc_dt'] );
                            if ( $forma === 'Troca de Mercadoria' ) {
                                $troca_alocada_vd = round( $troca_alocada_vd + $val_gravar, 2 );
                            }
                            $total_pago  = round( $total_pago + $val_gravar, 2 );
                            $restante_vd = max( 0.0, round( $restante_vd - $val_gravar, 2 ) );
                        }
                    }
                }
                if ( $troca_alocada_vd > 0.005 ) {
                    update_post_meta( $oid, '_motivo_troca_mercadoria', $motivo_troca_vd );
                    update_post_meta( $oid, '_troca_destino', $troca_destino_vd );
                    $order->update_meta_data( '_motivo_troca_mercadoria', $motivo_troca_vd );
                    $order->update_meta_data( '_troca_destino', $troca_destino_vd );
                    if ( $troca_destino_vd === 'estoque' ) {
                        update_post_meta( $oid, '_troca_pendente_estoque', '1' );
                        $order->update_meta_data( '_troca_pendente_estoque', '1' );
                        $order->add_order_note( sprintf( '🔄 TROCA DE MERCADORIA (ESTOQUE): Crédito de R$ %s registrado por %s. Peça/Origem: %s. [Aguardando conferência física no Estoque]', number_format( $troca_alocada_vd, 2, ',', '.' ), $operador_nome, $motivo_troca_vd ) );
                    } else {
                        $order->add_order_note( sprintf( '🔄 TROCA DE MERCADORIA (LOJA): Crédito de R$ %s registrado por %s. Peça/Origem: %s. [Troca pela Loja — Estoque ciente]', number_format( $troca_alocada_vd, 2, ',', '.' ), $operador_nome, $motivo_troca_vd ) );
                    }
                }
                if ( $troco_vd > 0.01 ) {
                    $order->add_order_note( 'Venda Direta com troco de R$ ' . number_format( $troco_vd, 2, ',', '.' ) . ' devolvido ao cliente (não somado ao faturamento).' );
                }

                sunday_processar_upload_comprovantes( $oid, 'comprovantes_pagamento' );
                sunday_atualizar_resumo_pagamento_bling( $order );

                $saldo_final = $total_final - $total_pago;

                if ( $total_final <= 0.009 ) {
                    $order->set_status( 'completed', 'Venda direta da loja concluída com 100% de desconto (sem saldo a receber).' );
                    $order->set_date_completed( $info_data_vd['local_dt'] );
                } elseif ( $total_pago <= 0 ) {
                    $order->set_status( 'liberado', 'Venda direta da loja registrada aguardando pagamento.' );
                } elseif ( $saldo_final <= 0.01 ) {
                    $order->set_status( 'completed', 'Venda direta da loja quitada 100% no balcão.' );
                    $order->set_date_completed( $info_data_vd['local_dt'] );
                } else {
                    $order->set_status( 'pago-aguardando-r', 'Venda direta da loja com pagamento parcial. Saldo: ' . wc_price( $saldo_final ) );
                }
                if ( ! empty( $info_data_vd['retroativa'] ) ) {
                    $order->add_order_note( sprintf( '📅 Data do fechamento da Venda Direta informada pelo caixa: %s (lançado em %s).', date_i18n( 'd/m/Y', strtotime( $info_data_vd['data_ymd'] ) ), current_time( 'd/m/Y H:i' ) ) );
                }

                $order->save();

                $url_vd = admin_url( 'admin.php?page=financeiro-loja&filtro_st=todos_status&acerto=sucesso&pedidos_ok=' . $oid );
                return $url_vd;
            }
        }
    }
    return null;
}

function sunday_processar_post_retificacao_diaadia( $usuario_atual, $pedido ) {
    $pedido_id = $pedido->get_id();
    if ( isset( $_POST['confirmar_retificacao_pagamento'] ) && check_admin_referer( 'retificar_pagamento_action', 'retificar_pagamento_nonce' ) ) {
        $GLOBALS['sunday_processando_acerto_financeiro'] = true;

        $motivo_ret    = sanitize_textarea_field( wp_unslash( $_POST['motivo_retificacao'] ?? '' ) );
        $novo_desconto = limpar_valor_moeda_php( $_POST['ret_desconto'] ?? '0' );
        $dep_bradesco  = limpar_valor_moeda_php( $_POST['pagto_deposito_bradesco'] ?? '0' );
        $dep_itau      = limpar_valor_moeda_php( $_POST['pagto_deposito_itau'] ?? '0' );
        $novos_pagamentos = array(
            'Dinheiro' => limpar_valor_moeda_php( $_POST['pagto_dinheiro'] ?? '0' ),
            'Crédito'  => limpar_valor_moeda_php( $_POST['pagto_credito'] ?? '0' ),
            'Débito'   => limpar_valor_moeda_php( $_POST['pagto_debito'] ?? '0' ),
            'Pix'      => limpar_valor_moeda_php( $_POST['pagto_pix'] ?? '0' ),
            'Boleto'   => limpar_valor_moeda_php( $_POST['pagto_boleto'] ?? '0' ),
            'Cheque'              => limpar_valor_moeda_php( $_POST['pagto_cheque'] ?? '0' ),
            'Troca de Mercadoria' => limpar_valor_moeda_php( $_POST['pagto_troca'] ?? '0' ),
        );
        $motivo_troca_ret  = sanitize_textarea_field( wp_unslash( $_POST['motivo_troca'] ?? '' ) );
        $troca_destino_ret = ( ( $_POST['troca_destino'] ?? 'estoque' ) === 'loja' ) ? 'loja' : 'estoque';
        $total_novo = array_sum( array_values( $novos_pagamentos ) ) + $dep_bradesco + $dep_itau;
        $desconto_antes_val = sunday_obter_total_desconto_acerto( $pedido );
        $valor_bruto_val    = (float) $pedido->get_total() + $desconto_antes_val;
        $liquido_previsto   = max( 0.0, $valor_bruto_val - $novo_desconto );

        if ( empty( $motivo_ret ) ) {
            echo '<div class="wrap"><div class="notice notice-error"><p><strong>Erro:</strong> É obrigatório informar o motivo da retificação para fins de auditoria.</p></div></div>';
        } elseif ( (float) ( $novos_pagamentos['Troca de Mercadoria'] ?? 0 ) > 0.005 && empty( $motivo_troca_ret ) ) {
            echo '<div class="wrap"><div class="notice notice-error"><p><strong>Erro:</strong> Ao informar uma <strong>Troca de Mercadoria</strong> na retificação, é obrigatório descrever a peça ou pedido de origem para auditoria.</p></div></div>';
        } elseif ( $novo_desconto > $valor_bruto_val + 0.01 ) {
            echo '<div class="wrap"><div class="notice notice-error"><p><strong>Erro (Trava Financeira):</strong> O desconto informado (R$ ' . esc_html( number_format( $novo_desconto, 2, ',', '.' ) ) . ') não pode ser maior que o valor bruto do pedido (R$ ' . esc_html( number_format( $valor_bruto_val, 2, ',', '.' ) ) . ').</p></div></div>';
        } elseif ( $pedido->get_status() === 'completed' && ! sunday_usuario_tem_visao_global_financeiro( $usuario_atual ) && $novo_desconto > $desconto_antes_val + 0.01 ) {
            echo '<div class="wrap"><div class="notice notice-error"><p><strong>Erro (Segurança Anti-Fraude):</strong> Este pedido já estava <strong>Concluído (100% quitado)</strong>. Usuários do perfil Loja não podem aumentar o desconto após a quitação (desconto atual: R$ ' . esc_html( number_format( $desconto_antes_val, 2, ',', '.' ) ) . '). Para conceder desconto adicional em venda já concluída, solicite à Gerência/Admin.</p></div></div>';
        } elseif ( $total_novo <= 0.005 && ! ( sunday_usuario_tem_visao_global_financeiro( $usuario_atual ) && ! sunday_usuario_eh_apenas_estoque( $usuario_atual ) ) ) {
            echo '<div class="wrap"><div class="notice notice-error"><p><strong>Erro:</strong> Informe pelo menos uma forma de pagamento com valor maior que R$ 0,00. Apenas a Gerência/Admin pode zerar e reabrir um pedido.</p></div></div>';
        } elseif ( $total_novo > $liquido_previsto + 0.01 ) {
            echo '<div class="wrap"><div class="notice notice-error"><p><strong>Erro (Trava Financeira):</strong> A soma das formas de pagamento informadas (R$ ' . esc_html( number_format( $total_novo, 2, ',', '.' ) ) . ') ultrapassa o valor líquido do pedido (R$ ' . esc_html( number_format( $liquido_previsto, 2, ',', '.' ) ) . '). Verifique se você esqueceu de zerar a forma de pagamento anterior.</p></div></div>';
        } elseif ( $pedido->get_status() === 'completed' && ! sunday_usuario_tem_visao_global_financeiro( $usuario_atual ) && $total_novo < $liquido_previsto - 0.01 ) {
            echo '<div class="wrap"><div class="notice notice-error"><p><strong>Erro (Segurança Anti-Fraude):</strong> Este pedido já estava <strong>Concluído (100% quitado)</strong>. Usuários do perfil Loja podem alterar apenas as modalidades de pagamento (ex: de Cartão para Pix), sendo obrigatório cobrir o valor total do pedido (R$ ' . esc_html( number_format( $liquido_previsto, 2, ',', '.' ) ) . '). Para reabrir ou estornar vendas já concluídas, solicite à Gerência/Admin.</p></div></div>';
        } else {
            // 1. Captura exatamente como estava ANTES para auditoria imutável
            $resumo_antes   = sunday_obter_texto_resumo_pagamentos( $pedido_id );
            $desconto_antes = sunday_obter_total_desconto_acerto( $pedido );

            // 1.5. Atualiza Desconto de Venda se foi alterado (sem mexer nas taxas de Frete, Mercadoria da Loja ou Devolução)
            if ( abs( $novo_desconto - $desconto_antes ) > 0.005 ) {
                foreach ( $pedido->get_fees() as $fee_id => $fee_obj ) {
                    $f_val  = (float) $fee_obj->get_total();
                    $f_name = (string) $fee_obj->get_name();
                    // Remove apenas taxas negativas de desconto (que NÃO iniciam com 'Devolu')
                    if ( $f_val < 0 && stripos( $f_name, 'Devolu' ) !== 0 ) {
                        $pedido->remove_item( $fee_id );
                    }
                }
                if ( $novo_desconto > 0 ) {
                    $nova_fee_desc = new WC_Order_Item_Fee();
                    $nova_fee_desc->set_name( 'Desconto de Venda - ' . wp_trim_words( $motivo_ret, 8, '...' ) );
                    $nova_fee_desc->set_total( (float) -$novo_desconto );
                    $nova_fee_desc->set_tax_status( 'none' );
                    $pedido->add_item( $nova_fee_desc );
                    update_post_meta( $pedido_id, '_motivo_desconto_venda', $motivo_ret );
                    $pedido->update_meta_data( '_motivo_desconto_venda', $motivo_ret );
                } else {
                    delete_post_meta( $pedido_id, '_motivo_desconto_venda' );
                    $pedido->delete_meta_data( '_motivo_desconto_venda' );
                }
                $pedido->calculate_totals( true );
            }

            // 2. Remove os registros antigos de _transacao_pagamento e grava os corrigidos
            delete_post_meta( $pedido_id, '_transacao_pagamento' );
            $pedido->delete_meta_data( '_transacao_pagamento' );
            foreach ( $novos_pagamentos as $forma => $val ) {
                if ( $val > 0 ) {
                    $transacao = array(
                        'valor'           => floatval( $val ),
                        'forma_pagamento' => sanitize_text_field( $forma ),
                        'data_utc'        => current_time( 'mysql', 1 ),
                        'usuario_id'      => get_current_user_id(),
                    );
                    add_post_meta( $pedido_id, '_transacao_pagamento', $transacao, false );
                    $pedido->add_meta_data( '_transacao_pagamento', $transacao, false );
                }
            }
            if ( $dep_bradesco > 0 ) {
                $t_brad = array(
                    'valor'           => floatval( $dep_bradesco ),
                    'forma_pagamento' => 'Depósito',
                    'instituicao'     => 'Bradesco',
                    'data_utc'        => current_time( 'mysql', 1 ),
                    'usuario_id'      => get_current_user_id(),
                );
                add_post_meta( $pedido_id, '_transacao_pagamento', $t_brad, false );
                $pedido->add_meta_data( '_transacao_pagamento', $t_brad, false );
            }
            if ( $dep_itau > 0 ) {
                $t_itau = array(
                    'valor'           => floatval( $dep_itau ),
                    'forma_pagamento' => 'Depósito',
                    'instituicao'     => 'Itaú',
                    'data_utc'        => current_time( 'mysql', 1 ),
                    'usuario_id'      => get_current_user_id(),
                );
                add_post_meta( $pedido_id, '_transacao_pagamento', $t_itau, false );
                $pedido->add_meta_data( '_transacao_pagamento', $t_itau, false );
            }
            $valor_troca_ret = (float) ( $novos_pagamentos['Troca de Mercadoria'] ?? 0 );
            if ( $valor_troca_ret <= 0.005 ) {
                delete_post_meta( $pedido_id, '_motivo_troca_mercadoria' );
                $pedido->delete_meta_data( '_motivo_troca_mercadoria' );
                delete_post_meta( $pedido_id, '_troca_destino' );
                $pedido->delete_meta_data( '_troca_destino' );
                delete_post_meta( $pedido_id, '_troca_pendente_estoque' );
                $pedido->delete_meta_data( '_troca_pendente_estoque' );
            } else {
                $dest_anterior_ret = (string) get_post_meta( $pedido_id, '_troca_destino', true );
                $pend_anterior_ret = (string) get_post_meta( $pedido_id, '_troca_pendente_estoque', true );
                update_post_meta( $pedido_id, '_motivo_troca_mercadoria', $motivo_troca_ret );
                $pedido->update_meta_data( '_motivo_troca_mercadoria', $motivo_troca_ret );
                update_post_meta( $pedido_id, '_troca_destino', $troca_destino_ret );
                $pedido->update_meta_data( '_troca_destino', $troca_destino_ret );
                $op_troca_ret = $usuario_atual->display_name . ' (' . $usuario_atual->user_login . ')';
                if ( $troca_destino_ret === 'estoque' ) {
                    if ( $pend_anterior_ret !== '1' && ( $pend_anterior_ret === '' || $dest_anterior_ret !== 'estoque' ) ) {
                        update_post_meta( $pedido_id, '_troca_pendente_estoque', '1' );
                        $pedido->update_meta_data( '_troca_pendente_estoque', '1' );
                        $pedido->add_order_note( sprintf( '🔄 TROCA DE MERCADORIA NA RETIFICAÇÃO (ESTOQUE): Crédito de R$ %s registrado por %s. Peça/Origem: %s. [Aguardando conferência física no Estoque]', number_format( $valor_troca_ret, 2, ',', '.' ), $op_troca_ret, $motivo_troca_ret ) );
                    }
                } else {
                    delete_post_meta( $pedido_id, '_troca_pendente_estoque' );
                    $pedido->delete_meta_data( '_troca_pendente_estoque' );
                    if ( $dest_anterior_ret !== 'loja' ) {
                        $pedido->add_order_note( sprintf( '🔄 TROCA DE MERCADORIA NA RETIFICAÇÃO (LOJA): Crédito de R$ %s registrado por %s. Peça/Origem: %s. [Troca pela Loja — Estoque ciente]', number_format( $valor_troca_ret, 2, ',', '.' ), $op_troca_ret, $motivo_troca_ret ) );
                    }
                }
            }

            // 3. Atualiza resumo no HPOS (para Bling e Dashboard) e processa comprovantes anexados
            sunday_processar_upload_comprovantes( $pedido_id, 'comprovantes_pagamento' );
            sunday_atualizar_resumo_pagamento_bling( $pedido );
            $resumo_depois = sunday_obter_texto_resumo_pagamentos( $pedido_id );

            // 4. Grava Nota de Auditoria Imutável ANTES -> DEPOIS + Motivo
            $op_nome = $usuario_atual->display_name . ' (' . $usuario_atual->user_login . ')';
            $linha_desc_aud = ( abs( $novo_desconto - $desconto_antes ) > 0.005 )
                ? sprintf( "\n• DESCONTO ANTES: R$ %s -> DEPOIS: R$ %s", number_format( $desconto_antes, 2, ',', '.' ), number_format( $novo_desconto, 2, ',', '.' ) )
                : '';
            $nota_auditoria = sprintf(
                "✏️ AUDITORIA — RETIFICAÇÃO DE PAGAMENTO/DESCONTO por %s:\n• PAGAMENTO ANTES: %s\n• PAGAMENTO DEPOIS: %s%s\n• MOTIVO INFORMADO: %s",
                $op_nome,
                $resumo_antes,
                $resumo_depois,
                $linha_desc_aud,
                $motivo_ret
            );
            $pedido->add_order_note( $nota_auditoria );

            // 5. Reavalia status (Concluído vs Pedido pronto quando zerado por Admin/Dono vs Pago parcialmente)
            $total_pedido = (float) $pedido->get_total();
            $saldo_novo   = $total_pedido - $total_novo;
            if ( $total_novo <= 0.005 && $saldo_novo > 0.01 ) {
                delete_post_meta( $pedido_id, '_pedido_lider_acerto' );
                $pedido->delete_meta_data( '_pedido_lider_acerto' );
                $pedido->set_status( 'liberado' );
            } elseif ( $saldo_novo <= 0.01 ) {
                $pedido->set_status( 'completed' );
            } else {
                $pedido->set_status( 'pago-aguardando-r' );
            }
            $pedido->save();

            $url_volta = admin_url( 'admin.php?page=financeiro-loja&filtro_st=todos_status&retificado_ok=1&pedido_ret=' . rawurlencode( '#' . $pedido->get_order_number() ) );
            return $url_volta;
        }
    }
    return null;
}

add_action( 'admin_init', function() {
    if ( ! is_admin() || ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' || ! empty( $GLOBALS['sunday_prg_handled'] ) ) {
        return;
    }
    $page_prg = sanitize_key( wp_unslash( $_GET['page'] ?? '' ) );
    if ( $page_prg === 'financeiro-loja-acerto' && ( isset( $_POST['cancelar_pedido_total_loja'] ) || isset( $_POST['finalizar_acerto_financeiro'] ) ) ) {
        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            wp_die( __( 'Acesso negado', 'woocommerce' ) );
        }
        $u_prg = wp_get_current_user();
        if ( sunday_usuario_eh_apenas_estoque( $u_prg ) ) {
            wp_die(
                '🔒 Segregação de Funções Sunday: O perfil Estoque é responsável pela separação física dos pedidos e não realiza baixa financeira ou aplicação de descontos no caixa.',
                'Acesso Restrito ao Caixa / Gerência',
                array( 'response' => 403, 'back_link' => true )
            );
        }
        $GLOBALS['sunday_prg_handled'] = true;
        if ( isset( $_POST['cancelar_pedido_total_loja'] ) ) {
            sunday_executar_handler_prg( function() use ( $u_prg ) { return sunday_processar_post_cancelamento_diaadia( $u_prg ); } );
        } else {
            sunday_executar_handler_prg( function() use ( $u_prg ) { return sunday_processar_post_acerto_diaadia( $u_prg ); } );
        }
    } elseif ( $page_prg === 'financeiro-loja-venda-direta' && isset( $_POST['salvar_venda_direta_loja'] ) ) {
        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            wp_die( __( 'Acesso negado', 'woocommerce' ) );
        }
        $u_prg = wp_get_current_user();
        if ( sunday_usuario_eh_apenas_estoque( $u_prg ) ) {
            wp_die( '🔒 Segregação de Funções Sunday: O perfil Estoque não realiza vendas diretas de balcão.', 'Acesso Restrito ao Caixa / Gerência', array( 'response' => 403, 'back_link' => true ) );
        }
        $GLOBALS['sunday_prg_handled'] = true;
        sunday_executar_handler_prg( function() use ( $u_prg ) { return sunday_processar_post_venda_direta_diaadia( $u_prg ); } );
    } elseif ( $page_prg === 'financeiro-loja-retificar' && isset( $_POST['confirmar_retificacao_pagamento'] ) ) {
        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            wp_die( 'Acesso negado.' );
        }
        $u_prg = wp_get_current_user();
        if ( sunday_usuario_eh_apenas_estoque( $u_prg ) ) {
            wp_die( '🔒 Segregação de Funções: O perfil Estoque não realiza retificações financeiras de caixa.', 'Acesso Restrito', array( 'response' => 403, 'back_link' => true ) );
        }
        $pid_prg = intval( $_REQUEST['pedido_id'] ?? 0 );
        $ped_prg = wc_get_order( $pid_prg );
        if ( ! $ped_prg || ! verificar_permissao_visualizacao_pedido_diaadia( $ped_prg, $u_prg ) ) {
            wp_die( '🔒 Pedido não encontrado ou você não tem permissão para retificar pedido de outra loja.', 'Acesso Negado', array( 'response' => 403, 'back_link' => true ) );
        }
        if ( ! in_array( $ped_prg->get_status(), array( 'completed', 'pago-aguardando-r' ), true ) ) {
            wp_die( '🔒 Bloqueio de Segurança: Apenas pedidos com status "Concluído" ou "Pago parcialmente" podem ser retificados por esta tela.', 'Status Inválido para Retificação', array( 'response' => 403, 'back_link' => true ) );
        }
        if ( ! sunday_usuario_tem_visao_global_financeiro( $u_prg ) && ! sunday_pedido_no_mes_atual( $ped_prg ) ) {
            wp_die( '🔒 Fechamento Mensal Sunday: Lojas podem retificar apenas pedidos do mês atual. Para corrigir pedidos de meses anteriores, solicite à Gerência/Administração (Domingo, Ornella ou Admin).', 'Mês Fechado para Retificação', array( 'response' => 403, 'back_link' => true ) );
        }
        $GLOBALS['sunday_prg_handled'] = true;
        sunday_executar_handler_prg( function() use ( $u_prg, $ped_prg ) { return sunday_processar_post_retificacao_diaadia( $u_prg, $ped_prg ); } );
    }
} );

function renderizar_pagina_acerto_financeiro_diaadia() {
    if ( ! current_user_can( 'edit_shop_orders' ) ) {
        wp_die( __( 'Acesso negado', 'woocommerce' ) );
    }
    $usuario_atual = wp_get_current_user();
    if ( sunday_usuario_eh_apenas_estoque( $usuario_atual ) ) {
        wp_die(
            '🔒 Segregação de Funções Sunday: O perfil Estoque é responsável pela separação física dos pedidos e não realiza baixa financeira ou aplicação de descontos no caixa.',
            'Acesso Restrito ao Caixa / Gerência',
            array( 'response' => 403, 'back_link' => true )
        );
    }

    // --- PROCESSAMENTO DE CANCELAMENTO TOTAL DO PEDIDO PELA LOJA ---
    sunday_exibir_erro_prg_transient();
    if ( empty( $GLOBALS['sunday_prg_handled'] ) && isset( $_POST['cancelar_pedido_total_loja'] ) ) {
        if ( sunday_executar_handler_prg( function() use ( $usuario_atual ) { return sunday_processar_post_cancelamento_diaadia( $usuario_atual ); } ) ) { return; }
    }

    if ( empty( $GLOBALS['sunday_prg_handled'] ) && isset( $_POST['finalizar_acerto_financeiro'] ) ) {
        if ( sunday_executar_handler_prg( function() use ( $usuario_atual ) { return sunday_processar_post_acerto_diaadia( $usuario_atual ); } ) ) { return; }
    }

    $pedido_ids_string = isset( $_GET['pedido_ids'] ) ? sanitize_text_field( wp_unslash( $_GET['pedido_ids'] ) ) : '';
    if ( empty( $pedido_ids_string ) ) {
        echo '<div class="wrap"><div class="notice notice-error"><p>Nenhum pedido selecionado. <a href="' . esc_url( admin_url( 'admin.php?page=financeiro-loja' ) ) . '">Voltar</a>.</p></div></div>';
        return;
    }

    $pedido_ids          = array_values( array_unique( array_filter( array_map( 'intval', array_map( 'trim', explode( ',', $pedido_ids_string ) ) ), function( $v ) { return $v > 0; } ) ) );
    $total_ja_pago       = 0;
    $valor_total_pedidos = 0;
    $pedidos_obj         = array();

    foreach ( $pedido_ids as $pedido_id ) {
        $pedido = wc_get_order( intval( $pedido_id ) );
        if ( $pedido ) {
            if ( ! verificar_permissao_visualizacao_pedido_diaadia( $pedido, $usuario_atual ) ) {
                wp_die( '🔒 Bloqueio de Segurança: Você não tem permissão para acessar pedido de outra loja.', 'Acesso Negado', array( 'response' => 403, 'back_link' => true ) );
            }
            $pedidos_obj[]        = $pedido;
            $valor_total_pedidos += round( (float) $pedido->get_total(), 2 );
            $pagamentos_do_pedido = listar_pagamentos_de_pedido_diaadia( $pedido_id );
            $total_ja_pago       += array_sum( array_map( function( $p ) { return isset( $p['valor'] ) ? floatval( $p['valor'] ) : 0; }, $pagamentos_do_pedido ) );
        }
    }

    $saldo_devedor   = $valor_total_pedidos - $total_ja_pago;
    $frete_existente = 0.0;
    foreach ( $pedidos_obj as $p_frete ) {
        $frete_existente += (float) $p_frete->get_shipping_total();
        foreach ( $p_frete->get_fees() as $fee_item ) {
            if ( stripos( $fee_item->get_name(), 'Frete Adicional' ) === 0 && (float) $fee_item->get_total() > 0 ) {
                $frete_existente += (float) $fee_item->get_total();
            }
        }
    }
    ?>
    <div class="wrap">
        <h1>Acerto Financeiro (Múltiplas Formas de Pagamento e Desconto)</h1>
        <p><a href="<?php echo esc_url( admin_url( 'admin.php?page=financeiro-loja' ) ); ?>" class="button">&larr; Voltar para a Lista de Pedidos</a></p>

        <h3>Pedidos Selecionados</h3>
        <table class="wp-list-table widefat fixed striped">
            <thead><tr><th>Pedido</th><th>Cliente</th><th>Área</th><th>Valor Total</th></tr></thead>
            <tbody>
            <?php foreach ( $pedidos_obj as $pedido ) :
                $cliente_manual_valor_acerto = get_post_meta( $pedido->get_id(), '_cliente_manual', true );
            ?>
                <tr>
                    <td><strong>#<?php echo esc_html( $pedido->get_order_number() ); ?></strong></td>
                    <td>
                        <?php echo esc_html( $cliente_manual_valor_acerto ?: $pedido->get_formatted_billing_full_name() ); ?>
                        <?php if ( sunday_pode_editar_cliente_manual( $pedido, $usuario_atual ) ) : ?>
                            <button type="button" class="button-link btn-editar-cliente-manual"
                                data-pid="<?php echo esc_attr( $pedido->get_id() ); ?>"
                                data-num="<?php echo esc_attr( $pedido->get_order_number() ); ?>"
                                data-nome="<?php echo esc_attr( $cliente_manual_valor_acerto ?: $pedido->get_formatted_billing_full_name() ); ?>"
                                title="Editar Nome do Cliente (Manual) — registrado em auditoria"
                                style="margin-left:4px; text-decoration:none; font-size:12.5px; cursor:pointer; vertical-align:middle;">✏️</button>
                        <?php endif; ?>
                    </td>
                    <td><strong><?php echo esc_html( get_post_meta( $pedido->get_id(), '_area_pedido', true ) ?: '—' ); ?></strong></td>
                    <td><strong>R$ <?php echo number_format( round( (float) $pedido->get_total(), 2 ), 2, ',', '.' ); ?></strong></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <div style="text-align: right; font-size: 1.2em; margin-top: 1em;">
            <p>Valor dos Pedidos: <strong>R$ <?php echo number_format( $valor_total_pedidos, 2, ',', '.' ); ?></strong></p>
            <p>Total Já Pago Anteriormente: <strong>R$ <?php echo number_format( $total_ja_pago, 2, ',', '.' ); ?></strong></p>
            <p>Saldo Devedor Atual: <strong style="color: #b91c1c;">R$ <?php echo number_format( $saldo_devedor, 2, ',', '.' ); ?></strong></p>
        </div>

        <?php
        if ( count( $pedido_ids ) === 1 && ! empty( $pedidos_obj ) ) :
            $pedido_unico         = $pedidos_obj[0];
            $pagamentos_do_pedido = listar_pagamentos_de_pedido_diaadia( $pedido_unico->get_id() );
            if ( ! empty( $pagamentos_do_pedido ) ) :
        ?>
        <div style="margin-top: 2em;">
            <h3>Histórico de Pagamentos Registrados no Pedido #<?php echo esc_html( $pedido_unico->get_order_number() ); ?></h3>
            <table class="wp-list-table widefat fixed striped">
                <thead><tr><th>Data</th><th>Forma de Pagamento</th><th>Instituição</th><th>Valor</th></tr></thead>
                <tbody>
                <?php foreach ( $pagamentos_do_pedido as $pg ) :
                    $data = DateTime::createFromFormat( 'Y-m-d H:i:s', $pg['data_utc'] );
                    if ( $data ) {
                        $data->setTimezone( new DateTimeZone( 'America/Sao_Paulo' ) );
                        $data_fmt = $data->format( 'd/m/Y H:i' );
                    } else {
                        $data_fmt = esc_html( $pg['data_utc'] );
                    }
                ?>
                    <tr>
                        <td><?php echo esc_html( $data_fmt ); ?></td>
                        <td><strong><?php echo esc_html( $pg['forma_pagamento'] ); ?></strong></td>
                        <td><?php echo esc_html( $pg['instituicao'] ?? '—' ); ?></td>
                        <td><?php echo wp_kses_post( wc_price( $pg['valor'] ) ); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
            endif;
        endif;
        ?>

        <form method="post" id="form-acerto" enctype="multipart/form-data" style="margin-top: 2em; background:#fff; padding:20px; border:1px solid #ccd0d4; border-radius:6px;">
            <input type="hidden" name="pedido_ids" value="<?php echo esc_attr( $pedido_ids_string ); ?>">
            <?php wp_nonce_field( 'acerto_financeiro_action', 'acerto_financeiro_nonce' ); ?>
            <?php
            $hoje_fech_ui   = current_time( 'Y-m-d' );
            $min_fech_ui    = sunday_usuario_tem_visao_global_financeiro( $usuario_atual ) ? '' : gmdate( 'Y-m-01', strtotime( $hoje_fech_ui ) );
            ?>
            <div style="margin-bottom:14px; padding:12px 16px; background:#f0f9ff; border:1px solid #bae6fd; border-left:4px solid #0284c7; border-radius:6px; display:flex; flex-wrap:wrap; align-items:center; gap:14px;">
                <div>
                    <label for="data_fechamento" style="font-weight:700; color:#0c4a6e;">📅 Data do Fechamento / Recebimento:</label>
                    <input type="date" name="data_fechamento" id="data_fechamento"
                        value="<?php echo esc_attr( $hoje_fech_ui ); ?>"
                        max="<?php echo esc_attr( $hoje_fech_ui ); ?>"
                        <?php if ( $min_fech_ui !== '' ) : ?>min="<?php echo esc_attr( $min_fech_ui ); ?>"<?php endif; ?>
                        required style="margin-left:8px; font-weight:600;">
                </div>
                <span style="font-size:12px; color:#0369a1;">Já vem preenchida com hoje. Altere apenas se o pagamento/fechamento na loja ocorreu em outro dia.</span>
            </div>
            <?php
            $lote_cliente_info = sunday_verificar_mesmo_cliente_lote( $pedidos_obj );
            if ( count( $pedido_ids ) > 1 ) :
                if ( $lote_cliente_info['mesmo_cliente'] ) : ?>
                    <div style="margin-bottom:14px; padding:10px 14px; background:#dcfce7; border:1px solid #86efac; border-left:4px solid #16a34a; border-radius:6px; color:#14532d; font-size:13px;">
                        <strong>✅ Mesmo cliente identificado no lote:</strong> <?php echo esc_html( $lote_cliente_info['cliente_label'] ); ?> — <strong>Desconto em lote habilitado</strong> (será rateado proporcionalmente entre os pedidos).
                    </div>
                <?php else : ?>
                    <div style="margin-bottom:14px; padding:10px 14px; background:#fffbeb; border:1px solid #fde68a; border-left:4px solid #d97706; border-radius:6px; color:#92400e; font-size:13px;">
                        <strong>⚠️ Clientes diferentes selecionados no lote:</strong> <?php echo esc_html( $lote_cliente_info['motivo_bloqueio'] ); ?><br>
                        O recebimento em lote funciona normalmente, mas o <strong>desconto em lote está bloqueado</strong> (permitido apenas para pedidos do mesmo cliente).
                    </div>
                <?php endif;
            endif;
            ?>
            <div style="display: flex; gap: 30px; align-items: flex-start; flex-wrap: wrap;">
                <?php if ( count( $pedido_ids ) === 1 ) : ?>
                <div style="flex: 1; min-width: 280px;">
                    <h3>1. Desconto Comercial / Frete</h3>
                    <p class="description">🔒 <em>Os produtos separados pelo Estoque estão protegidos. Aqui você pode registrar desconto financeiro ou frete adicional.</em></p>
                    <table class="form-table">
                        <tr>
                            <th scope="row"><label for="descontos_venda" style="color:#b91c1c;">🏷️ (-) Descontos</label></th>
                            <td>
                                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                    <input type="text" name="descontos_venda" id="descontos_venda" value="0" step="0.01" class="calc-input">
                                    <button type="button" id="btn-desconto-7-dinheiro" class="button" style="background:#dcfce7; border-color:#16a34a; color:#15803d; font-weight:700;" title="Aplica 7% de desconto para pagamento em Dinheiro, preenche o motivo e sugere o valor líquido em Dinheiro">💵 Aplicar 7% (Dinheiro)</button>
                                </div>
                                <p class="description">Atalho da regra de 7% em Dinheiro (todos os campos continuam editáveis para outros descontos).</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="motivo_desconto_venda">📝 Motivo do Desconto</label></th>
                            <td><input type="text" name="motivo_desconto_venda" id="motivo_desconto_venda" value="" placeholder="Obrigatório se houver desconto (Ex: Pgto à vista / Aprovado gerência)" style="width:100%;"></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="add_frete">🚚 Frete à Parte (Fora do Pedido)</label></th>
                            <td>
                                <input type="text" name="add_frete" id="add_frete" value="0" step="0.01" class="calc-input">
                                <p class="description">Apenas informativo para as lojas e gerência — <strong>não soma</strong> no total nem na baixa do pedido.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="add_mercadoria_loja" style="color:#6d28d9;">🏪 (+) Mercadoria da Loja</label></th>
                            <td>
                                <input type="text" name="add_mercadoria_loja" id="add_mercadoria_loja" value="0" step="0.01" class="calc-input">
                                <p class="description">Peças retiradas da prateleira da própria Loja (não desconta do Estoque Central).</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="desc_mercadoria_loja">📝 Obs. Peças da Loja</label></th>
                            <td>
                                    <input type="text" name="desc_mercadoria_loja" id="desc_mercadoria_loja" value="" placeholder="Ex: 2 fios da vitrine" style="width:100%;">
                                    <div style="margin-top:6px;">
                                        <input type="text" id="busca_produto_mloja" placeholder="🔎 Opcional: buscar produto do site (SKU ou nome) para preencher valor e peça..." style="width:100%; font-size:12px;" autocomplete="off">
                                        <div id="resultados_produto_mloja" style="display:none; margin-top:4px; border:1px solid #cbd5e1; border-radius:4px; max-height:140px; overflow-y:auto; background:#fff;"></div>
                                    </div>
                                </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="devolucao_itens" style="color:#9a3412;">↩️ (-) Devolução / Item Cancelado</label></th>
                            <td>
                                <input type="text" name="devolucao_itens" id="devolucao_itens" value="0" step="0.01" class="calc-input">
                                <p class="description">Abate valor de peça(s) que o cliente desistiu e avisa o Estoque para recolher.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="motivo_devolucao_itens">📝 Peça Devolvida / Motivo</label></th>
                            <td><input type="text" name="motivo_devolucao_itens" id="motivo_devolucao_itens" value="" placeholder="Obrigatório se houver devolução (Ex: 2 fios SKU...)" style="width:100%;"></td>
                        </tr>
                    </table>
                </div>
                <?php elseif ( $lote_cliente_info['mesmo_cliente'] ) : ?>
                <div style="flex: 1; min-width: 280px;">
                    <h3>1. Desconto Comercial em Lote (Mesmo Cliente)</h3>
                    <p class="description">🏷️ <em>O desconto abaixo será rateado proporcionalmente entre os <?php echo count( $pedidos_obj ); ?> pedidos de <strong><?php echo esc_html( $lote_cliente_info['cliente_label'] ); ?></strong>. (Frete, mercadoria da loja e devolução continuam individuais.)</em></p>
                    <table class="form-table">
                        <tr>
                            <th scope="row"><label for="descontos_venda" style="color:#b91c1c;">🏷️ (-) Desconto Total do Lote</label></th>
                            <td>
                                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                    <input type="text" name="descontos_venda" id="descontos_venda" value="0" step="0.01" class="calc-input">
                                    <button type="button" id="btn-desconto-7-dinheiro" class="button" style="background:#dcfce7; border-color:#16a34a; color:#15803d; font-weight:700;" title="Aplica 7% de desconto sobre a mercadoria do lote para pagamento em Dinheiro">💵 Aplicar 7% (Dinheiro)</button>
                                </div>
                                <p class="description">Atalho da regra de 7% em Dinheiro sobre o total de mercadorias do lote.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="motivo_desconto_venda">📝 Motivo do Desconto</label></th>
                            <td><input type="text" name="motivo_desconto_venda" id="motivo_desconto_venda" value="" placeholder="Obrigatório se houver desconto (Ex: Pgto à vista em lote / Aprovado gerência)" style="width:100%;"></td>
                        </tr>
                    </table>
                </div>
                <?php else : ?>
                <div style="flex: 1; min-width: 280px;">
                    <h3>1. Desconto em Lote Indisponível</h3>
                    <p><em>Campos de desconto desabilitados porque este lote contém pedidos de clientes diferentes.</em></p>
                </div>
                <?php endif; ?>

                <div style="flex: 1; min-width: 320px;">
                    <h3>2. Registrar Formas de Pagamento Recebidas</h3>
                    <p class="description"><em>Você pode preencher mais de uma forma de pagamento no mesmo pedido (ex: R$ 50,00 no Crédito e R$ 50,00 no Dinheiro).</em></p>
                    <table class="form-table">
                        <tr>
                            <th scope="row"><label for="pagto_dinheiro">💵 Dinheiro</label></th>
                            <td>
                                <div style="display:flex; gap:6px; align-items:center;">
                                    <input type="text" name="pagto_dinheiro" id="pagto_dinheiro" value="0" step="0.01" class="calc-input">
                                    <button type="button" class="button btn-preencher-saldo" data-target="pagto_dinheiro" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante a pagar">= Saldo</button>
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="pagto_credito">💳 Cartão de Crédito</label></th>
                            <td>
                                <div style="display:flex; gap:6px; align-items:center;">
                                    <input type="text" name="pagto_credito" id="pagto_credito" value="0" step="0.01" class="calc-input">
                                    <button type="button" class="button btn-preencher-saldo" data-target="pagto_credito" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante a pagar">= Saldo</button>
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="pagto_debito">💳 Cartão de Débito</label></th>
                            <td>
                                <div style="display:flex; gap:6px; align-items:center;">
                                    <input type="text" name="pagto_debito" id="pagto_debito" value="0" step="0.01" class="calc-input">
                                    <button type="button" class="button btn-preencher-saldo" data-target="pagto_debito" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante a pagar">= Saldo</button>
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="pagto_pix">💠 Pix</label></th>
                            <td>
                                <div style="display:flex; gap:6px; align-items:center;">
                                    <input type="text" name="pagto_pix" id="pagto_pix" value="0" step="0.01" class="calc-input">
                                    <button type="button" class="button btn-preencher-saldo" data-target="pagto_pix" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante a pagar">= Saldo</button>
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="pagto_boleto">🧾 Boleto Bancário</label></th>
                            <td>
                                <div style="display:flex; gap:6px; align-items:center;">
                                    <input type="text" name="pagto_boleto" id="pagto_boleto" value="0" step="0.01" class="calc-input">
                                    <button type="button" class="button btn-preencher-saldo" data-target="pagto_boleto" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante a pagar">= Saldo</button>
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="pagto_deposito">🏦 Depósito Bancário</label></th>
                            <td>
                                <div style="display:flex; gap:6px; align-items:center;">
                                    <input type="text" name="pagto_deposito" id="pagto_deposito" value="0" step="0.01" class="calc-input">
                                    <button type="button" class="button btn-preencher-saldo" data-target="pagto_deposito" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante a pagar">= Saldo</button>
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row" style="padding-left: 25px;">Instituição (Depósito) <span style="color:red;">*</span></th>
                            <td>
                                <fieldset>
                                    <label for="inst_bradesco" style="margin-right: 15px;">
                                        <input type="radio" name="pagto_deposito_inst" id="inst_bradesco" value="Bradesco"> Bradesco
                                    </label>
                                    <label for="inst_itau">
                                        <input type="radio" name="pagto_deposito_inst" id="inst_itau" value="Itaú"> Itaú
                                    </label>
                                    <p class="description">Obrigatório se houver valor em Depósito.</p>
                                </fieldset>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="pagto_cheque">📄 Cheque</label></th>
                            <td>
                                <div style="display:flex; gap:6px; align-items:center;">
                                    <input type="text" name="pagto_cheque" id="pagto_cheque" value="0" step="0.01" class="calc-input">
                                    <button type="button" class="button btn-preencher-saldo" data-target="pagto_cheque" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante a pagar">= Saldo</button>
                                </div>
                            </td>
                        </tr>
                        <?php if ( count( $pedidos_obj ) === 1 || ! empty( $lote_cliente_info['mesmo_cliente'] ) ) : ?>
                        <tr style="background:#f0f9ff; border-top:2px solid #bae6fd;">
                            <th scope="row"><label for="pagto_troca" style="color:#0369a1;">🔄 Troca de Mercadoria</label></th>
                            <td>
                                <div style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;">
                                    <input type="text" name="pagto_troca" id="pagto_troca" value="0" step="0.01" class="calc-input" style="border-color:#38bdf8; font-weight:700; color:#0369a1;">
                                    <button type="button" class="button btn-preencher-saldo" data-target="pagto_troca" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#e0f2fe; border-color:#7dd3fc;" title="Preencher com o saldo restante">= Saldo</button>
                                    <button type="button" id="btn-limpar-troca" class="button" style="font-size:11px; padding:2px 8px; height:30px; color:#64748b;" title="Zerar valor e descrição da troca">Limpar</button>
                                </div>
                                <div style="margin-top:8px; max-width:520px; background:#fff; border:1px solid #bae6fd; border-radius:6px; padding:10px;">
                                    <div style="font-size:12px; font-weight:600; color:#0369a1; margin-bottom:4px;">🔎 Buscar produto do site (SKU ou nome) para sugerir valor:</div>
                                    <input type="text" id="busca_produto_troca" placeholder="Digite SKU ou nome da peça (mín. 2 letras)..." style="width:100%;" autocomplete="off">
                                    <div id="resultados_produto_troca" style="display:none; margin-top:4px; border:1px solid #cbd5e1; border-radius:4px; max-height:160px; overflow-y:auto; background:#fff;"></div>
                                    <div style="margin-top:8px;">
                                        <label for="motivo_troca" style="font-size:12px; font-weight:600;">Descrição da Troca / Pedido de Origem (obrigatório se &gt; R$ 0,00):</label><br>
                                        <input type="text" name="motivo_troca" id="motivo_troca" placeholder="Ex: Troca referente ao pedido #491800 — SKU / peça" style="width:100%; margin-top:3px;">
                                    </div>
                                    <div style="margin-top:8px; font-size:12px;">
                                        <strong>Destino da peça trocada:</strong>
                                        <label style="margin-left:8px;"><input type="radio" name="troca_destino" value="estoque" checked> 📦 Vai para o Estoque (notificar conferência)</label>
                                        <label style="margin-left:10px;"><input type="radio" name="troca_destino" value="loja"> 🏪 Troca pela Loja (apenas ciência)</label>
                                    </div>
                                </div>
                            </td>
                        </tr>
                        <?php else : ?>
                        <tr style="background:#f8fafc;">
                            <th scope="row" style="color:#64748b;">🔄 Troca de Mercadoria</th>
                            <td style="color:#64748b; font-size:12px;">🔒 Troca em lote disponível apenas quando todos os pedidos pertencem ao <strong>mesmo cliente</strong>.</td>
                        </tr>
                        <?php endif; ?>
                        <tr>
                            <th scope="row"><label for="comprovantes_pagamento" style="color:#1d4ed8;">📎 Comprovante / Extrato</label></th>
                            <td>
                                <input type="file" name="comprovantes_pagamento[]" id="comprovantes_pagamento" multiple accept=".jpg,.jpeg,.png,.webp,.pdf" style="max-width:100%;">
                                <p class="description">Opcional — JPG, PNG, WebP ou PDF (até 10 MB). Aceita vários arquivos (Pix, Depósito, Cartão). Salvo em pasta privada sem gerar miniaturas.</p>
                                <?php if ( count( $pedido_ids ) === 1 ) { echo sunday_renderizar_badges_comprovantes( $pedido_ids[0] ); } ?>
                            </td>
                        </tr>
                    </table>
                </div>
            </div>
            <hr>
            <div style="font-size: 1.4em; text-align: right; line-height: 1.8;">
                Total a PAGAR (Saldo Devedor − Descontos + Frete + Mercadoria − Devolução): <strong id="total-a-pagar-display">R$ 0,00</strong><br>
                Valor Recebido (soma das formas de pagamento): <strong id="total-recebido-display">R$ 0,00</strong><br>
                Saldo Final da Transação: <strong id="saldo-display">R$ 0,00</strong>
            </div>
            <input type="hidden" name="finalizar_acerto_financeiro" value="1">
            <p class="submit" style="text-align: right;">
                <button type="button" id="btn-abrir-modal-acerto" class="button button-primary button-hero" style="background:#0284c7; border-color:#0284c7; border-radius:6px;">Finalizar Acerto e Enviar Dados</button>
            </p>
        </form>

        <!-- MODAL MODERNO DE CONFIRMAÇÃO PADRONIZADO -->
        <div id="sunday-modal-confirm" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.62); z-index:999999; align-items:center; justify-content:center; backdrop-filter:blur(2px);">
            <div style="background:#fff; width:92%; max-width:500px; border-radius:12px; box-shadow:0 20px 45px rgba(0,0,0,0.28); overflow:hidden; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;">
                <div style="background:linear-gradient(135deg,#0f172a 0%,#0369a1 100%); color:#fff; padding:16px 20px; display:flex; justify-content:space-between; align-items:center;">
                    <div style="font-size:15px; font-weight:700;">💠 Confirmar Registro de Acerto Financeiro</div>
                    <button type="button" id="sunday-modal-close" style="background:none; border:none; color:#bae6fd; font-size:20px; cursor:pointer; line-height:1;">&times;</button>
                </div>
                <div style="padding:18px 20px; color:#1e293b; font-size:13px;">
                    <p style="margin:0 0 12px 0; color:#475569;">Revise o resumo abaixo antes de gravar definitivamente no caixa e enviar os dados:</p>
                    <div id="sunday-modal-resumo-lista" style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:12px 14px; margin-bottom:14px; line-height:1.7;"></div>
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:14px;">
                        <div style="background:#f0f9ff; border:1px solid #bae6fd; border-radius:8px; padding:10px 12px;">
                            <div style="font-size:10.5px; text-transform:uppercase; color:#0369a1; font-weight:700;">Total a Pagar</div>
                            <div id="modal-val-pagar" style="font-size:17px; font-weight:800; color:#0f172a;">R$ 0,00</div>
                        </div>
                        <div style="background:#f0fdf4; border:1px solid #bbf7d0; border-radius:8px; padding:10px 12px;">
                            <div style="font-size:10.5px; text-transform:uppercase; color:#15803d; font-weight:700;">Recebido Agora</div>
                            <div id="modal-val-recebido" style="font-size:17px; font-weight:800; color:#15803d;">R$ 0,00</div>
                        </div>
                    </div>
                    <div style="text-align:right; font-size:13.5px; padding:8px 12px; background:#f8fafc; border-radius:6px; border:1px solid #e2e8f0;">
                        Saldo Final: <strong id="modal-val-saldo" style="font-size:15px;">R$ 0,00</strong>
                    </div>
                </div>
                <div style="padding:12px 20px; background:#f8fafc; border-top:1px solid #e2e8f0; display:flex; justify-content:flex-end; gap:10px;">
                    <button type="button" id="sunday-modal-cancelar" class="button button-large">Voltar e Revisar</button>
                    <button type="button" id="sunday-modal-confirmar-envio" class="button button-primary button-large" style="background:#16a34a; border-color:#16a34a; font-weight:700;">✅ Confirmar e Gravar Acerto</button>
                </div>
            </div>
        </div>

        <!-- MODAL PADRONIZADO DE AVISO / VALIDAÇÃO (SUBSTITUI ALERT NATIVO) -->
        <div id="sunday-modal-aviso" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.62); z-index:999999; align-items:center; justify-content:center; backdrop-filter:blur(2px);">
            <div style="background:#fff; width:92%; max-width:440px; border-radius:12px; box-shadow:0 20px 45px rgba(0,0,0,0.28); overflow:hidden; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;">
                <div style="background:linear-gradient(135deg,#9a3412 0%,#d97706 100%); color:#fff; padding:15px 20px; display:flex; justify-content:space-between; align-items:center;">
                    <div id="sunday-aviso-titulo" style="font-size:15px; font-weight:700;">⚠️ Atenção — Campo Obrigatório</div>
                    <button type="button" id="sunday-aviso-close" style="background:none; border:none; color:#fef3c7; font-size:20px; cursor:pointer; line-height:1;">&times;</button>
                </div>
                <div style="padding:18px 20px; color:#1e293b; font-size:13.5px; line-height:1.6;">
                    <p id="sunday-aviso-msg" style="margin:0;"></p>
                </div>
                <div style="padding:12px 20px; background:#f8fafc; border-top:1px solid #e2e8f0; display:flex; justify-content:flex-end;">
                    <button type="button" id="sunday-aviso-ok" class="button button-primary button-large" style="background:#d97706; border-color:#d97706; font-weight:700;">Entendi, vou preencher</button>
                </div>
            </div>
        </div>

        <!-- MODAL PADRONIZADO DE CONFIRMAÇÃO — 7% DINHEIRO -->
        <div id="sunday-modal-7pct" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.62); z-index:999999; align-items:center; justify-content:center; backdrop-filter:blur(2px);">
            <div style="background:#fff; width:92%; max-width:460px; border-radius:12px; box-shadow:0 20px 45px rgba(0,0,0,0.28); overflow:hidden; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;">
                <div style="background:linear-gradient(135deg,#9a3412 0%,#d97706 100%); color:#fff; padding:15px 20px; display:flex; justify-content:space-between; align-items:center;">
                    <div style="font-size:15px; font-weight:700;">⚠️ Confirmar Desconto 7% em Dinheiro</div>
                    <button type="button" id="sunday-7pct-close" style="background:none; border:none; color:#fef3c7; font-size:20px; cursor:pointer; line-height:1;">&times;</button>
                </div>
                <div style="padding:18px 20px; color:#1e293b; font-size:13.5px; line-height:1.6;">
                    <p style="margin:0;">Existem valores preenchidos em outras formas de pagamento. Aplicar <strong>7% em Dinheiro</strong> irá zerar os demais campos. Deseja continuar?</p>
                </div>
                <div style="padding:12px 20px; background:#f8fafc; border-top:1px solid #e2e8f0; display:flex; justify-content:flex-end; gap:10px;">
                    <button type="button" id="sunday-7pct-cancel" class="button button-large">Cancelar</button>
                    <button type="button" id="sunday-7pct-confirm" class="button button-primary button-large" style="background:#16a34a; border-color:#16a34a; font-weight:700;">✅ Aplicar 7% em Dinheiro</button>
                </div>
            </div>
        </div>

        <?php if ( count( $pedido_ids ) === 1 ) : ?>
        <form method="post" id="form-cancelar-total" style="margin-top:20px; background:#fef2f2; border:1px solid #fecaca; border-left:4px solid #dc2626; padding:16px 20px; border-radius:6px;">
            <?php wp_nonce_field( 'cancelar_pedido_loja_action', 'cancelar_pedido_loja_nonce' ); ?>
            <input type="hidden" name="pedido_id_cancelar" value="<?php echo esc_attr( $pedido_ids[0] ); ?>">
            <input type="hidden" name="cancelar_pedido_total_loja" value="1">
            <h3 style="margin-top:0; color:#991b1b;">❌ Cancelamento Total (Cliente desistiu do pedido inteiro)</h3>
            <p style="margin:0 0 10px 0; color:#7f1d1d;">Esta ação muda o pedido para <strong>Cancelado Loja</strong>, zera o valor no caixa da Loja e envia um alerta imediato para o Estoque recolher o pacote.</p>
            <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:center;">
                <input type="text" name="motivo_cancelamento_total" id="motivo_cancelamento_total" placeholder="Informe o motivo do cancelamento total (obrigatório)" style="flex:1; min-width:260px;">
                <button type="button" id="btn-abrir-modal-cancelar" class="button" style="background:#dc2626; border-color:#dc2626; color:#fff; font-weight:700;">❌ Cancelar Pedido Inteiro (Devolver ao Estoque)</button>
            </div>
        </form>

        <!-- MODAL PADRONIZADO DE CONFIRMAÇÃO DE CANCELAMENTO TOTAL -->
        <div id="sunday-modal-cancelar-total" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.62); z-index:999999; align-items:center; justify-content:center; backdrop-filter:blur(2px);">
            <div style="background:#fff; width:92%; max-width:480px; border-radius:12px; box-shadow:0 20px 45px rgba(0,0,0,0.28); overflow:hidden; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;">
                <div style="background:linear-gradient(135deg,#7f1d1d 0%,#dc2626 100%); color:#fff; padding:16px 20px; display:flex; justify-content:space-between; align-items:center;">
                    <div style="font-size:15px; font-weight:700;">❌ Confirmar Cancelamento Total do Pedido</div>
                    <button type="button" id="sunday-can-close" style="background:none; border:none; color:#fecaca; font-size:20px; cursor:pointer; line-height:1;">&times;</button>
                </div>
                <div style="padding:18px 20px; color:#1e293b; font-size:13.5px; line-height:1.6;">
                    <p style="margin:0 0 12px 0;">Tem certeza que deseja <strong>CANCELAR ESTE PEDIDO INTEIRO</strong> e devolvê-lo para conferência do Estoque?</p>
                    <div style="background:#fef2f2; border:1px solid #fecaca; border-radius:8px; padding:10px 14px; font-size:12.5px; color:#7f1d1d;">
                        <strong>Motivo registrado na auditoria:</strong><br>
                        <span id="sunday-can-motivo-preview" style="font-style:italic;"></span>
                    </div>
                </div>
                <div style="padding:12px 20px; background:#f8fafc; border-top:1px solid #e2e8f0; display:flex; justify-content:flex-end; gap:10px;">
                    <button type="button" id="sunday-can-voltar" class="button button-large">Voltar</button>
                    <button type="button" id="sunday-can-confirmar" class="button button-primary button-large" style="background:#dc2626; border-color:#dc2626; font-weight:700;">❌ Confirmar Cancelamento</button>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <?php sunday_renderizar_modal_editar_cliente_manual(); ?>
    <script>
        function limparValorMoeda(valorFormatado) {
            if (!valorFormatado || typeof valorFormatado !== 'string') return 0;
            let valorLimpo = valorFormatado.replace('R$', '').trim().replace(/\./g, '').replace(',', '.');
            let numero = parseFloat(valorLimpo);
            return isNaN(numero) ? 0 : numero;
        }

        function formatarCampoMoeda(campo) {
            let valor = campo.value.replace(/\D/g, '');
            if (valor === '' || parseInt(valor, 10) === 0) {
                campo.value = (0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
                return;
            }
            let valorNumerico = parseInt(valor, 10) / 100;
            campo.value = valorNumerico.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
        }

        document.addEventListener('DOMContentLoaded', function () {
            const form = document.getElementById('form-acerto');
            if (!form) return;

            const saldoDevedorBase = <?php echo json_encode( (float) $saldo_devedor ); ?>;
            const freteExistenteBase = <?php echo json_encode( (float) $frete_existente ); ?>;
            const totalPagarDisplay = document.getElementById('total-a-pagar-display');
            const totalRecebidoDisplay = document.getElementById('total-recebido-display');
            const saldoDisplay = document.getElementById('saldo-display');
            const formatarMoedaDisplay = (valor) => Number(valor).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });

            const camposMoedaIds = [
                'descontos_venda', 'add_frete', 'add_mercadoria_loja', 'devolucao_itens',
                'pagto_dinheiro', 'pagto_deposito', 'pagto_pix', 'pagto_boleto', 'pagto_credito', 'pagto_debito', 'pagto_cheque', 'pagto_troca'
            ];

            function calcularTudo() {
                let totalAjustes = 0;
                if (document.getElementById('descontos_venda')) {
                    totalAjustes -= limparValorMoeda(document.getElementById('descontos_venda').value);
                }
// Frete à parte não entra no cálculo da baixa do pedido
                if (document.getElementById('add_mercadoria_loja')) {
                    totalAjustes += limparValorMoeda(document.getElementById('add_mercadoria_loja').value);
                }
                if (document.getElementById('devolucao_itens')) {
                    totalAjustes -= limparValorMoeda(document.getElementById('devolucao_itens').value);
                }

                const pagtoDinheiro = limparValorMoeda(document.getElementById('pagto_dinheiro').value);
                const pagtoDeposito = limparValorMoeda(document.getElementById('pagto_deposito').value);
                const pagtoPix      = limparValorMoeda(document.getElementById('pagto_pix').value);
                const pagtoBoleto   = limparValorMoeda(document.getElementById('pagto_boleto').value);
                const pagtoCredito  = limparValorMoeda(document.getElementById('pagto_credito').value);
                const pagtoDebito   = limparValorMoeda(document.getElementById('pagto_debito').value);
                const pagtoCheque   = limparValorMoeda(document.getElementById('pagto_cheque').value);
                const elTrocaInput  = document.getElementById('pagto_troca');
                const pagtoTroca    = elTrocaInput ? limparValorMoeda(elTrocaInput.value) : 0;

                const totalAPagarFinal   = Math.max(0, saldoDevedorBase + totalAjustes);
                const totalRecebidoAgora = pagtoDinheiro + pagtoDeposito + pagtoPix + pagtoBoleto + pagtoCredito + pagtoDebito + pagtoCheque + pagtoTroca;
                const saldoFinal         = totalRecebidoAgora - totalAPagarFinal;

                totalPagarDisplay.innerText    = formatarMoedaDisplay(totalAPagarFinal);
                totalRecebidoDisplay.innerText = formatarMoedaDisplay(totalRecebidoAgora);

                if (saldoFinal < -0.01) {
                    saldoDisplay.innerText   = 'Falta receber: ' + formatarMoedaDisplay(Math.abs(saldoFinal));
                    saldoDisplay.style.color = '#b91c1c';
                } else if (saldoFinal > 0.01) {
                    saldoDisplay.innerText   = 'Troco: ' + formatarMoedaDisplay(saldoFinal);
                    saldoDisplay.style.color = '#1d4ed8';
                } else {
                    saldoDisplay.innerText   = 'Quitado (' + formatarMoedaDisplay(0) + ')';
                    saldoDisplay.style.color = '#15803d';
                }
            }

            camposMoedaIds.forEach(id => {
                const campo = document.getElementById(id);
                if (campo) {
                    campo.addEventListener('input', function() {
                        formatarCampoMoeda(this);
                        calcularTudo();
                    });
                    campo.addEventListener('blur', function() {
                        formatarCampoMoeda(this);
                        calcularTudo();
                    });
                    formatarCampoMoeda(campo);
                }
            });

            calcularTudo();

            // Botão rápido: Regra de 7% de desconto para pagamento em Dinheiro (P2-1)
            const btnDesc7 = document.getElementById('btn-desconto-7-dinheiro');
            if (btnDesc7) {
                btnDesc7.addEventListener('click', function() {
                    const elDesc   = document.getElementById('descontos_venda');
                    const elMotivo = document.getElementById('motivo_desconto_venda');
                    const elFrete  = document.getElementById('add_frete');
                    const elMLoja  = document.getElementById('add_mercadoria_loja');
                    const elDev    = document.getElementById('devolucao_itens');
                    const elDin    = document.getElementById('pagto_dinheiro');

                    const vFrete = elFrete ? limparValorMoeda(elFrete.value) : 0;
                    const vMLoja = elMLoja ? limparValorMoeda(elMLoja.value) : 0;
                    const vDev   = elDev ? limparValorMoeda(elDev.value) : 0;

                    const elTroca7 = document.getElementById('pagto_troca');
                    const vTroca7  = elTroca7 ? limparValorMoeda(elTroca7.value) : 0;

                    // Base de mercadoria (não aplica desconto sobre frete nem sobre o crédito de troca)
                    const baseMercadoria = Math.max(0, saldoDevedorBase - freteExistenteBase + vMLoja - vDev - vTroca7);
                    const desconto7      = Math.round(baseMercadoria * 0.07 * 100) / 100;
                    const valorLiquido   = Math.max(0, Math.round((saldoDevedorBase + vMLoja - vDev - desconto7 - vTroca7) * 100) / 100);

                    const aplicar7PctDinheiro = () => {
                        outrasFormas.forEach(idForma => {
                            const elFp = document.getElementById(idForma);
                            if (elFp) {
                                elFp.value = formatarMoedaDisplay(0);
                            }
                        });

                        if (elDesc) {
                            elDesc.value = formatarMoedaDisplay(desconto7);
                        }
                        if (elMotivo) {
                            elMotivo.value = 'Desconto 7% — Pagamento em Dinheiro';
                        }
                        if (elDin) {
                            elDin.value = formatarMoedaDisplay(valorLiquido);
                        }

                        [elDesc, elMotivo, elDin].forEach(el => {
                            if (!el) return;
                            el.style.borderColor = '#16a34a';
                            el.style.boxShadow   = '0 0 0 2px rgba(22,163,74,0.25)';
                            setTimeout(() => { el.style.borderColor = ''; el.style.boxShadow = ''; }, 1400);
                        });

                        calcularTudo();
                    };

                    // Confirma via modal padronizado antes de zerar outras formas de pagamento já preenchidas
                    const outrasFormas = ['pagto_credito', 'pagto_debito', 'pagto_pix', 'pagto_boleto', 'pagto_deposito', 'pagto_cheque'];
                    const temOutroValor = outrasFormas.some(idForma => {
                        const elFp = document.getElementById(idForma);
                        return elFp && limparValorMoeda(elFp.value) > 0.009;
                    });
                    if (temOutroValor) {
                        const modal7 = document.getElementById('sunday-modal-7pct');
                        const btnOk7 = document.getElementById('sunday-7pct-confirm');
                        const btnCancel7 = document.getElementById('sunday-7pct-cancel');
                        const btnClose7 = document.getElementById('sunday-7pct-close');
                        if (modal7 && btnOk7) {
                            const fechar7 = () => { modal7.style.display = 'none'; };
                            btnOk7.onclick = () => { fechar7(); aplicar7PctDinheiro(); };
                            if (btnCancel7) btnCancel7.onclick = fechar7;
                            if (btnClose7) btnClose7.onclick = fechar7;
                            modal7.onclick = (ev) => { if (ev.target === modal7) fechar7(); };
                            modal7.style.display = 'flex';
                            return;
                        }
                    }

                    aplicar7PctDinheiro();
                });
            }

            // Atalho rápido: Botão = Saldo para preencher o valor restante na modalidade escolhida (P3-1)
            // Busca AJAX opcional de produto para Mercadoria Retirada da Loja (Acerto)
            const elBuscaML = document.getElementById('busca_produto_mloja');
            const elResML   = document.getElementById('resultados_produto_mloja');
            if (elBuscaML && elResML) {
                let timerML = null;
                const nonceML = <?php echo wp_json_encode( wp_create_nonce( 'sunday_buscar_produto_troca' ) ); ?>;
                elBuscaML.addEventListener('input', function() {
                    clearTimeout(timerML);
                    const q = this.value.trim();
                    if (q.length < 2) { elResML.style.display = 'none'; elResML.innerHTML = ''; return; }
                    timerML = setTimeout(() => {
                        fetch(ajaxurl + '?action=sunday_buscar_produto_troca&_ajax_nonce=' + encodeURIComponent(nonceML) + '&q=' + encodeURIComponent(q))
                            .then(r => r.json())
                            .then(resp => {
                                elResML.innerHTML = '';
                                if (!resp.success || !resp.data || !resp.data.length) {
                                    elResML.innerHTML = '<div style="padding:6px 8px; color:#64748b; font-size:12px;">Nenhum produto encontrado.</div>';
                                    elResML.style.display = 'block';
                                    return;
                                }
                                resp.data.forEach(item => {
                                    const row = document.createElement('div');
                                    row.style.cssText = 'padding:6px 8px; cursor:pointer; border-bottom:1px solid #f1f5f9; font-size:12px;';
                                    row.textContent = (item.sku ? '[' + item.sku + '] ' : '') + item.nome + ' — ' + formatarMoedaDisplay(item.preco);
                                    row.onmouseenter = () => { row.style.background = '#f5f3ff'; };
                                    row.onmouseleave = () => { row.style.background = '#fff'; };
                                    row.onclick = () => {
                                        const elV = document.getElementById('add_mercadoria_loja');
                                        const elD = document.getElementById('desc_mercadoria_loja');
                                        if (elV) elV.value = formatarMoedaDisplay(limparValorMoeda(elV.value) + Number(item.preco || 0));
                                        const labelItem = (item.sku ? 'SKU ' + item.sku + ' — ' : '') + item.nome;
                                        if (elD) elD.value = elD.value.trim() ? (elD.value.trim() + ' + ' + labelItem) : labelItem;
                                        elResML.style.display = 'none';
                                        elBuscaML.value = '';
                                        calcularTudo();
                                    };
                                    elResML.appendChild(row);
                                });
                                elResML.style.display = 'block';
                            });
                    }, 280);
                });
            }

            const btnLimparTr = document.getElementById('btn-limpar-troca');
            if (btnLimparTr) {
                btnLimparTr.addEventListener('click', function() {
                    const elT = document.getElementById('pagto_troca');
                    const elM = document.getElementById('motivo_troca');
                    const elB = document.getElementById('busca_produto_troca');
                    if (elT) elT.value = formatarMoedaDisplay(0);
                    if (elM) elM.value = '';
                    if (elB) elB.value = '';
                    calcularTudo();
                });
            }

            // Busca AJAX de produto por SKU ou nome (Troca de Mercadoria - Acerto)
            const elBuscaTroca = document.getElementById('busca_produto_troca');
            const elResTroca   = document.getElementById('resultados_produto_troca');
            if (elBuscaTroca && elResTroca) {
                let timerTroca = null;
                const nonceTroca = <?php echo wp_json_encode( wp_create_nonce( 'sunday_buscar_produto_troca' ) ); ?>;
                elBuscaTroca.addEventListener('input', function() {
                    clearTimeout(timerTroca);
                    const q = this.value.trim();
                    if (q.length < 2) { elResTroca.style.display = 'none'; elResTroca.innerHTML = ''; return; }
                    timerTroca = setTimeout(() => {
                        fetch(ajaxurl + '?action=sunday_buscar_produto_troca&_ajax_nonce=' + encodeURIComponent(nonceTroca) + '&q=' + encodeURIComponent(q))
                            .then(r => r.json())
                            .then(resp => {
                                elResTroca.innerHTML = '';
                                if (!resp.success || !resp.data || !resp.data.length) {
                                    elResTroca.innerHTML = '<div style="padding:6px 8px; color:#64748b; font-size:12px;">Nenhum produto encontrado.</div>';
                                    elResTroca.style.display = 'block';
                                    return;
                                }
                                resp.data.forEach(item => {
                                    const row = document.createElement('div');
                                    row.style.cssText = 'padding:6px 8px; cursor:pointer; border-bottom:1px solid #f1f5f9; font-size:12px;';
                                    row.textContent = (item.sku ? '[' + item.sku + '] ' : '') + item.nome + ' — ' + formatarMoedaDisplay(item.preco);
                                    row.onmouseenter = () => { row.style.background = '#f0f9ff'; };
                                    row.onmouseleave = () => { row.style.background = '#fff'; };
                                    row.onclick = () => {
                                        const elT = document.getElementById('pagto_troca');
                                        const elM = document.getElementById('motivo_troca');
                                        if (elT) elT.value = formatarMoedaDisplay(limparValorMoeda(elT.value) + Number(item.preco || 0));
                                        const labelItem = (item.sku ? 'SKU ' + item.sku + ' — ' : '') + item.nome;
                                        if (elM) elM.value = elM.value.trim() ? (elM.value.trim() + ' + ' + labelItem) : labelItem;
                                        elResTroca.style.display = 'none';
                                        elBuscaTroca.value = '';
                                        calcularTudo();
                                    };
                                    elResTroca.appendChild(row);
                                });
                                elResTroca.style.display = 'block';
                            });
                    }, 280);
                });
            }

            document.querySelectorAll('.btn-preencher-saldo').forEach(btn => {
                btn.addEventListener('click', function() {
                    const targetId = this.getAttribute('data-target');
                    const targetEl = document.getElementById(targetId);
                    if (!targetEl) return;

                    const elDesc  = document.getElementById('descontos_venda');
                    const elFrete = document.getElementById('add_frete');
                    const elMLoja = document.getElementById('add_mercadoria_loja');
                    const elDev   = document.getElementById('devolucao_itens');

                    const vDesc  = elDesc ? limparValorMoeda(elDesc.value) : 0;
                    const vFrete = elFrete ? limparValorMoeda(elFrete.value) : 0;
                    const vMLoja = elMLoja ? limparValorMoeda(elMLoja.value) : 0;
                    const vDev   = elDev ? limparValorMoeda(elDev.value) : 0;

                    const totalPagar = Math.max(0, Math.round((saldoDevedorBase + vFrete + vMLoja - vDesc - vDev) * 100) / 100);

                    const todosInputs = ['pagto_dinheiro', 'pagto_credito', 'pagto_debito', 'pagto_pix', 'pagto_boleto', 'pagto_deposito', 'pagto_cheque', 'pagto_troca'];
                    let somaOutros = 0;
                    todosInputs.forEach(id => {
                        if (id !== targetId) {
                            const el = document.getElementById(id);
                            if (el) somaOutros += limparValorMoeda(el.value);
                        }
                    });

                    const saldoRestante = Math.max(0, Math.round((totalPagar - somaOutros) * 100) / 100);
                    targetEl.value = formatarMoedaDisplay(saldoRestante);

                    targetEl.style.borderColor = '#0284c7';
                    targetEl.style.boxShadow   = '0 0 0 2px rgba(2,132,199,0.25)';
                    setTimeout(() => { targetEl.style.borderColor = ''; targetEl.style.boxShadow = ''; }, 1200);

                    calcularTudo();
                });
            });

            const modalEl       = document.getElementById('sunday-modal-confirm');
            const btnAbrirModal = document.getElementById('btn-abrir-modal-acerto');
            const btnFechar1    = document.getElementById('sunday-modal-close');
            const btnFechar2    = document.getElementById('sunday-modal-cancelar');
            const btnConfirmar  = document.getElementById('sunday-modal-confirmar-envio');
            const listaResumoEl = document.getElementById('sunday-modal-resumo-lista');

            function fecharModal() {
                if (modalEl) modalEl.style.display = 'none';
            }
            if (btnFechar1) btnFechar1.addEventListener('click', fecharModal);
            if (btnFechar2) btnFechar2.addEventListener('click', fecharModal);

            if (btnAbrirModal) {
                btnAbrirModal.addEventListener('click', function() {
                    let avisoCampoFoco = null;
                    const avisoModal   = document.getElementById('sunday-modal-aviso');
                    const avisoTitulo  = document.getElementById('sunday-aviso-titulo');
                    const avisoMsg     = document.getElementById('sunday-aviso-msg');
                    const abrirAviso   = (titulo, msg, campo) => {
                        avisoTitulo.innerText = titulo;
                        avisoMsg.innerHTML    = msg;
                        avisoCampoFoco        = campo;
                        avisoModal.style.display = 'flex';
                    };
                    const fecharAviso  = () => {
                        avisoModal.style.display = 'none';
                        if (avisoCampoFoco) {
                            avisoCampoFoco.focus();
                            avisoCampoFoco.style.borderColor = '#d97706';
                            avisoCampoFoco.style.boxShadow   = '0 0 0 2px rgba(217,119,6,0.25)';
                        }
                    };
                    document.getElementById('sunday-aviso-ok').onclick    = fecharAviso;
                    document.getElementById('sunday-aviso-close').onclick = fecharAviso;

                    const descCampo  = document.getElementById('descontos_venda');
                    const descMotivo = document.getElementById('motivo_desconto_venda');
                    const vDescAcerto = descCampo ? limparValorMoeda(descCampo.value) : 0;
                    if (vDescAcerto > 0 && (!descMotivo || descMotivo.value.trim() === '')) {
                        abrirAviso('🏷️ Motivo do Desconto Obrigatório', 'Para manter a transparência e a auditoria entre todos os setores, informe o <strong>Motivo do Desconto</strong> antes de prosseguir.', descMotivo);
                        return;
                    }
                    const devCampo  = document.getElementById('devolucao_itens');
                    const elMLojaAcerto = document.getElementById('add_mercadoria_loja');
                    const elFreteAcerto = document.getElementById('add_frete');
                    const vMLojaAcerto  = elMLojaAcerto ? limparValorMoeda(elMLojaAcerto.value) : 0;
                    const vFreteAcerto  = elFreteAcerto ? limparValorMoeda(elFreteAcerto.value) : 0;
                    const vDevAcerto    = devCampo ? limparValorMoeda(devCampo.value) : 0;
                    const maxDescAcerto = Math.max(0, Math.round((saldoDevedorBase + vMLojaAcerto + vFreteAcerto - vDevAcerto) * 100) / 100);
                    if (vDescAcerto > maxDescAcerto + 0.005) {
                        abrirAviso('🏷️ Desconto Acima do Limite', 'O <strong>Desconto Comercial</strong> (' + formatarMoedaDisplay(vDescAcerto) + ') não pode ultrapassar o saldo devedor restante (' + formatarMoedaDisplay(maxDescAcerto) + '). Para reduzir abaixo do sinal já pago, utilize o campo <em>Devolução / Item Cancelado</em>.', descCampo);
                        return;
                    }
                    const devMotivo = document.getElementById('motivo_devolucao_itens');
                    if (devCampo && limparValorMoeda(devCampo.value) > 0 && (!devMotivo || devMotivo.value.trim() === '')) {
                        abrirAviso('↩️ Motivo da Devolução Obrigatório', 'Informe qual <strong>peça foi devolvida</strong> ou o motivo do cancelamento para alertar a equipe do Estoque.', devMotivo);
                        return;
                    }
                    const elTrocaVal = document.getElementById('pagto_troca');
                    const elMotTroca = document.getElementById('motivo_troca');
                    if (elTrocaVal && limparValorMoeda(elTrocaVal.value) > 0 && elMotTroca && !elMotTroca.value.trim()) {
                        abrirAviso('🔄 Descrição da Troca Obrigatória', 'Para manter a auditoria e o controle do estoque, preencha a <strong>Descrição da Troca / Pedido de Origem</strong> antes de continuar.', elMotTroca);
                        return;
                    }

                    const depVal  = limparValorMoeda(document.getElementById('pagto_deposito').value);
                    const depInst = document.querySelector('input[name="pagto_deposito_inst"]:checked');
                    if (depVal > 0 && !depInst) {
                        abrirAviso('🏦 Selecione o Banco do Depósito', 'Como há valor preenchido em <strong>Depósito Bancário</strong>, selecione a instituição (<strong>Bradesco</strong> ou <strong>Itaú</strong>).', document.getElementById('inst_bradesco'));
                        return;
                    }

                    // Se for Acerto em Lote (múltiplos pedidos), é obrigatório informar pagamento > 0
                    const isLote = <?php echo json_encode( count( $pedido_ids ) > 1 ); ?>;
                    const totalRecebidoNum = ['pagto_dinheiro','pagto_credito','pagto_debito','pagto_pix','pagto_boleto','pagto_deposito','pagto_cheque','pagto_troca']
                        .reduce((acc, id) => {
                            const el = document.getElementById(id);
                            return acc + (el ? limparValorMoeda(el.value) : 0);
                        }, 0);
                    const saldoLiquidoLote = Math.max(0, Math.round((saldoDevedorBase - vDescAcerto) * 100) / 100);
                    if (isLote && totalRecebidoNum <= 0.005 && saldoLiquidoLote > 0.01) {
                        abrirAviso('💳 Valor Obrigatório no Lote', 'Para realizar o <strong>acerto em lote</strong> dos pedidos selecionados, informe pelo menos uma forma de pagamento com valor maior que R$ 0,00.', document.getElementById('pagto_dinheiro'));
                        return;
                    }

                    // Monta resumo visual limpo dentro do modal
                    let itensHtml = [];
                    const formasMap = [
                        ['pagto_dinheiro', '💵 Dinheiro'],
                        ['pagto_credito',  '💳 Cartão de Crédito'],
                        ['pagto_debito',   '💳 Cartão de Débito'],
                        ['pagto_pix',      '💠 Pix'],
                        ['pagto_boleto',   '🧾 Boleto Bancário'],
                        ['pagto_deposito', '🏦 Depósito (' + (depInst ? depInst.value : '') + ')'],
                        ['pagto_cheque',   '📄 Cheque'],
                        ['pagto_troca',    '🔄 Troca de Mercadoria']
                    ];
                    formasMap.forEach(([id, lbl]) => {
                        const el = document.getElementById(id);
                        const v  = el ? limparValorMoeda(el.value) : 0;
                        if (v > 0) itensHtml.push('<div><strong>' + lbl + ':</strong> ' + formatarMoedaDisplay(v) + '</div>');
                    });
                    if (itensHtml.length === 0) {
                        itensHtml.push('<div style="color:#b45309;"><em>Nenhum valor de pagamento preenchido (apenas ajustes).</em></div>');
                    }

                    const vDesc = document.getElementById('descontos_venda') ? limparValorMoeda(document.getElementById('descontos_venda').value) : 0;
                    const vFret = document.getElementById('add_frete') ? limparValorMoeda(document.getElementById('add_frete').value) : 0;
                    const vMLoj = document.getElementById('add_mercadoria_loja') ? limparValorMoeda(document.getElementById('add_mercadoria_loja').value) : 0;
                    const vDev  = devCampo ? limparValorMoeda(devCampo.value) : 0;
                    const escHtml  = (s) => String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
                    const mDescTxt = descMotivo ? descMotivo.value.trim() : '';
                    if (vDesc > 0) itensHtml.push('<div style="color:#b91c1c;"><strong>🏷️ Desconto:</strong> -' + formatarMoedaDisplay(vDesc) + (mDescTxt ? ' <em>(' + escHtml(mDescTxt) + ')</em>' : '') + '</div>');
                    if (vFret > 0) itensHtml.push('<div><strong>🚚 Frete Adicional:</strong> +' + formatarMoedaDisplay(vFret) + '</div>');
                    if (vMLoj > 0) itensHtml.push('<div style="color:#6d28d9;"><strong>🏪 Mercadoria da Loja:</strong> +' + formatarMoedaDisplay(vMLoj) + '</div>');
                    if (vDev > 0)  itensHtml.push('<div style="color:#9a3412;"><strong>↩️ Devolução de Item:</strong> -' + formatarMoedaDisplay(vDev) + ' <span style="display:block; font-size:11px; color:#b45309;">ℹ️ Lembrete: devolução parcial exige ajuste manual de SKU no estoque após conferência.</span></div>');
                    const compInput = document.getElementById('comprovantes_pagamento');
                    if (compInput && compInput.files && compInput.files.length > 0) {
                        itensHtml.push('<div style="color:#1d4ed8;"><strong>📎 Comprovante(s) anexado(s):</strong> ' + compInput.files.length + ' arquivo(s)</div>');
                    }

                    listaResumoEl.innerHTML = itensHtml.join('');
                    document.getElementById('modal-val-pagar').innerText    = totalPagarDisplay.innerText;
                    document.getElementById('modal-val-recebido').innerText = totalRecebidoDisplay.innerText;
                    const mSaldo = document.getElementById('modal-val-saldo');
                    mSaldo.innerText   = saldoDisplay.innerText;
                    mSaldo.style.color = saldoDisplay.style.color;

                    modalEl.style.display = 'flex';
                });
            }

            if (btnConfirmar) {
                btnConfirmar.addEventListener('click', function() {
                    btnConfirmar.disabled = true;
                    btnConfirmar.innerText = 'Gravando...';
                    form.submit();
                });
            }

            // Modal padronizado para Cancelamento Total pela Loja (substitui confirm() nativo)
            const formCancelar = document.getElementById('form-cancelar-total');
            const btnAbrirCan  = document.getElementById('btn-abrir-modal-cancelar');
            const modalCan     = document.getElementById('sunday-modal-cancelar-total');
            const btnCanClose  = document.getElementById('sunday-can-close');
            const btnCanVoltar = document.getElementById('sunday-can-voltar');
            const btnCanConf   = document.getElementById('sunday-can-confirmar');
            const elMotivoCan  = document.getElementById('motivo_cancelamento_total');

            const fecharModalCan = () => { if (modalCan) modalCan.style.display = 'none'; };
            if (btnCanClose)  btnCanClose.addEventListener('click', fecharModalCan);
            if (btnCanVoltar) btnCanVoltar.addEventListener('click', fecharModalCan);

            if (btnAbrirCan && formCancelar && modalCan) {
                btnAbrirCan.addEventListener('click', function() {
                    const mot = elMotivoCan ? elMotivoCan.value.trim() : '';
                    if (!mot) {
                        const avisoModal = document.getElementById('sunday-modal-aviso');
                        document.getElementById('sunday-aviso-titulo').innerText = '❌ Motivo do Cancelamento Obrigatório';
                        document.getElementById('sunday-aviso-msg').innerHTML    = 'Informe o <strong>motivo do cancelamento total</strong> antes de devolver o pedido ao Estoque.';
                        avisoModal.style.display = 'flex';
                        const fecharAv = () => {
                            avisoModal.style.display = 'none';
                            if (elMotivoCan) {
                                elMotivoCan.focus();
                                elMotivoCan.style.borderColor = '#dc2626';
                                elMotivoCan.style.boxShadow   = '0 0 0 2px rgba(220,38,38,0.25)';
                            }
                        };
                        document.getElementById('sunday-aviso-ok').onclick    = fecharAv;
                        document.getElementById('sunday-aviso-close').onclick = fecharAv;
                        return;
                    }
                    document.getElementById('sunday-can-motivo-preview').innerText = mot;
                    modalCan.style.display = 'flex';
                });
            }
            if (btnCanConf && formCancelar) {
                btnCanConf.addEventListener('click', function() {
                    btnCanConf.disabled = true;
                    btnCanConf.innerText = 'Cancelando...';
                    formCancelar.submit();
                });
            }

            // Fechamento de Modais com tecla ESC e Clique no Backdrop (P3-2)
            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape' || e.keyCode === 27) {
                    const modais = document.querySelectorAll('#sunday-modal-confirm, #sunday-modal-aviso, #sunday-modal-cancelar-total');
                    modais.forEach(m => {
                        if (m && m.style.display !== 'none') {
                            m.style.display = 'none';
                        }
                    });
                }
            });

            document.querySelectorAll('#sunday-modal-confirm, #sunday-modal-aviso, #sunday-modal-cancelar-total').forEach(m => {
                m.addEventListener('click', function(e) {
                    if (e.target === m) {
                        m.style.display = 'none';
                    }
                });
            });
        });
    </script>
    <?php
}

/**
 * 15. CENÁRIO 2: Nova Venda Direta 100% da Prateleira da Loja (sem passar pelo Estoque Central).
 */
function renderizar_pagina_venda_direta_loja_diaadia() {
    if ( ! current_user_can( 'edit_shop_orders' ) ) {
        wp_die( 'Acesso negado.' );
    }
    $usuario_atual = wp_get_current_user();
    if ( sunday_usuario_eh_apenas_estoque( $usuario_atual ) ) {
        wp_die( '🔒 Segregação de Funções: O perfil Estoque não registra vendas diretas no caixa da Loja.', 'Acesso Restrito', array( 'response' => 403, 'back_link' => true ) );
    }

    $visao_global  = sunday_usuario_tem_visao_global_financeiro( $usuario_atual );
    $area_restrita = sunday_obter_area_restrita_usuario( $usuario_atual );

    // Processamento da Nova Venda Direta da Loja
    sunday_exibir_erro_prg_transient();
    if ( empty( $GLOBALS['sunday_prg_handled'] ) && isset( $_POST['salvar_venda_direta_loja'] ) ) {
        if ( sunday_executar_handler_prg( function() use ( $usuario_atual ) { return sunday_processar_post_venda_direta_diaadia( $usuario_atual ); } ) ) { return; }
    }
    ?>
    <div class="wrap">
        <h1 style="display:flex; align-items:center; gap:8px;">
            🏪 Nova Venda Direta da Prateleira da Loja
        </h1>
        <p><a href="<?php echo esc_url( admin_url( 'admin.php?page=financeiro-loja' ) ); ?>" class="button">&larr; Voltar para o Financeiro</a></p>

        <div class="notice notice-info">
            <p><strong>💡 Como funciona:</strong> Use esta tela quando o cliente comprar peças retiradas <strong>diretamente da prateleira da Loja</strong> (sem precisar passar pelo Estoque Central separar). O valor entra separado nos relatórios como <strong>Retirado Direto da Loja</strong> e não causa furo no estoque do galpão.</p>
        </div>

        <form method="post" id="form-venda-direta" enctype="multipart/form-data" style="background:#fff; padding:22px; border:1px solid #cbd5e1; border-radius:8px; margin-top:14px;">
            <?php wp_nonce_field( 'venda_direta_loja_action', 'venda_direta_loja_nonce' ); ?>

            <div style="display:flex; gap:30px; flex-wrap:wrap; align-items:flex-start;">
                <div style="flex:1; min-width:300px;">
                    <h3>1. Dados da Venda e Mercadoria da Loja</h3>
                    <table class="form-table">
                        <tr>
                            <th><label for="cliente_nome">Cliente</label></th>
                            <td><input type="text" name="cliente_nome" id="cliente_nome" required placeholder="Nome do cliente" style="width:100%;"></td>
                        </tr>
                        <tr>
                            <th><label for="vendedor_nome">Vendedor(a)</label></th>
                            <td><input type="text" name="vendedor_nome" id="vendedor_nome" value="<?php echo esc_attr( $usuario_atual->display_name ); ?>" style="width:100%;"></td>
                        </tr>
                        <?php
                        $hoje_vd_ui = current_time( 'Y-m-d' );
                        $min_vd_ui  = $visao_global ? '' : gmdate( 'Y-m-01', strtotime( $hoje_vd_ui ) );
                        ?>
                        <tr>
                            <th><label for="vd_data_fechamento">📅 Data do Fechamento</label></th>
                            <td>
                                <input type="date" name="data_fechamento" id="vd_data_fechamento"
                                    value="<?php echo esc_attr( $hoje_vd_ui ); ?>"
                                    max="<?php echo esc_attr( $hoje_vd_ui ); ?>"
                                    <?php if ( $min_vd_ui !== '' ) : ?>min="<?php echo esc_attr( $min_vd_ui ); ?>"<?php endif; ?>
                                    required>
                                <p class="description">Já vem com hoje; altere se a venda foi fechada em outro dia.</p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="area_venda">Loja de Origem</label></th>
                            <td>
                                <?php if ( $visao_global ) : ?>
                                    <select name="area_venda" id="area_venda">
                                        <option value="L1">L1 - Loja 1</option>
                                        <option value="L3">L3 - Loja 3</option>
                                        <option value="L2">L2 - Representantes</option>
                                    </select>
                                <?php else : ?>
                                    <strong><?php echo esc_html( $area_restrita ); ?></strong>
                                    <input type="hidden" name="area_venda" value="<?php echo esc_attr( $area_restrita ); ?>">
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="desc_pecas">Peças Retiradas da Loja</label></th>
                            <td>
                                <input type="text" name="desc_pecas" id="desc_pecas" placeholder="Ex: 3 fios pedra vitrine + fechos" style="width:100%;">
                                <div style="margin-top:6px;">
                                    <input type="text" id="vd_busca_produto_pecas" placeholder="🔎 Opcional: buscar produto do site (SKU ou nome) para somar valor e descrição..." style="width:100%; font-size:12px;" autocomplete="off">
                                    <div id="vd_resultados_produto_pecas" style="display:none; margin-top:4px; border:1px solid #cbd5e1; border-radius:4px; max-height:140px; overflow-y:auto; background:#fff;"></div>
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="valor_mercadoria_direta" style="color:#6d28d9;">🏪 Valor Mercadoria (R$) *</label></th>
                            <td><input type="text" name="valor_mercadoria_direta" id="valor_mercadoria_direta" value="0" required class="vd-calc"></td>
                        </tr>
                        <tr>
                            <th><label for="desconto_direta" style="color:#b91c1c;">🏷️ (-) Desconto (R$)</label></th>
                            <td>
                                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                    <input type="text" name="desconto_direta" id="desconto_direta" value="0" class="vd-calc">
                                    <button type="button" id="btn-vd-desconto-7" class="button" style="background:#dcfce7; border-color:#16a34a; color:#15803d; font-weight:700;" title="Aplica 7% de desconto para pagamento em Dinheiro, preenche o motivo e sugere o valor líquido em Dinheiro">💵 Aplicar 7% (Dinheiro)</button>
                                </div>
                                <p class="description">Atalho da regra de 7% em Dinheiro (todos os campos continuam editáveis).</p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="motivo_desconto_direta">📝 Motivo do Desconto</label></th>
                            <td><input type="text" name="motivo_desconto_direta" id="motivo_desconto_direta" value="" placeholder="Obrigatório se houver desconto (Ex: Pgto à vista / Aprovado gerência)" style="width:100%;"></td>
                        </tr>
                        <tr>
                            <th><label for="frete_direta">🚚 Frete à Parte (Fora do Pedido)</label></th>
                            <td>
                                <input type="text" name="frete_direta" id="frete_direta" value="0" class="vd-calc">
                                <p class="description">Apenas informativo — não soma na cobrança nem no caixa.</p>
                            </td>
                        </tr>
                    </table>
                </div>

                <div style="flex:1; min-width:300px;">
                    <h3>2. Formas de Pagamento Recebidas</h3>
                    <table class="form-table">
                        <tr><th><label for="vd_dinheiro">💵 Dinheiro</label></th><td><div style="display:flex; gap:6px; align-items:center;"><input type="text" name="pagto_dinheiro" id="vd_dinheiro" value="0" class="vd-calc"><button type="button" class="button btn-vd-preencher-saldo" data-target="vd_dinheiro" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante a pagar">= Saldo</button></div></td></tr>
                        <tr><th><label for="vd_credito">💳 Cartão de Crédito</label></th><td><div style="display:flex; gap:6px; align-items:center;"><input type="text" name="pagto_credito" id="vd_credito" value="0" class="vd-calc"><button type="button" class="button btn-vd-preencher-saldo" data-target="vd_credito" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante a pagar">= Saldo</button></div></td></tr>
                        <tr><th><label for="vd_debito">💳 Cartão de Débito</label></th><td><div style="display:flex; gap:6px; align-items:center;"><input type="text" name="pagto_debito" id="vd_debito" value="0" class="vd-calc"><button type="button" class="button btn-vd-preencher-saldo" data-target="vd_debito" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante a pagar">= Saldo</button></div></td></tr>
                        <tr><th><label for="vd_pix">💠 Pix</label></th><td><div style="display:flex; gap:6px; align-items:center;"><input type="text" name="pagto_pix" id="vd_pix" value="0" class="vd-calc"><button type="button" class="button btn-vd-preencher-saldo" data-target="vd_pix" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante a pagar">= Saldo</button></div></td></tr>
                        <tr><th><label for="vd_boleto">🧾 Boleto Bancário</label></th><td><div style="display:flex; gap:6px; align-items:center;"><input type="text" name="pagto_boleto" id="vd_boleto" value="0" class="vd-calc"><button type="button" class="button btn-vd-preencher-saldo" data-target="vd_boleto" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante a pagar">= Saldo</button></div></td></tr>
                        <tr><th><label for="vd_deposito">🏦 Depósito Bancário</label></th><td><div style="display:flex; gap:6px; align-items:center;"><input type="text" name="pagto_deposito" id="vd_deposito" value="0" class="vd-calc"><button type="button" class="button btn-vd-preencher-saldo" data-target="vd_deposito" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante a pagar">= Saldo</button></div></td></tr>
                        <tr>
                            <th style="padding-left:20px;">Instituição (Depósito)</th>
                            <td>
                                <label style="margin-right:14px;"><input type="radio" name="pagto_deposito_inst" value="Bradesco"> Bradesco</label>
                                <label><input type="radio" name="pagto_deposito_inst" value="Itaú"> Itaú</label>
                            </td>
                        </tr>
                        <tr><th><label for="vd_cheque">📄 Cheque</label></th><td><div style="display:flex; gap:6px; align-items:center;"><input type="text" name="pagto_cheque" id="vd_cheque" value="0" class="vd-calc"><button type="button" class="button btn-vd-preencher-saldo" data-target="vd_cheque" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante a pagar">= Saldo</button></div></td></tr>
                            <tr style="background:#f0f9ff;">
                                <th><label for="vd_troca" style="color:#0369a1;">🔄 Troca de Mercadoria</label></th>
                                <td>
                                    <div style="display:flex; gap:6px; align-items:center;">
                                        <input type="text" name="pagto_troca" id="vd_troca" value="0" class="vd-calc" style="border-color:#38bdf8; font-weight:700; color:#0369a1;">
                                        <button type="button" class="button btn-vd-preencher-saldo" data-target="vd_troca" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#e0f2fe; border-color:#7dd3fc;" title="Preencher com o saldo restante">= Saldo</button>
                                        <button type="button" id="btn-vd-limpar-troca" class="button" style="font-size:11px; padding:2px 8px; height:30px; color:#64748b;" title="Zerar valor e descrição da troca">Limpar</button>
                                    </div>
                                    <div style="margin-top:8px; background:#fff; border:1px solid #bae6fd; border-radius:6px; padding:8px;">
                                        <input type="text" id="vd_busca_produto_troca" placeholder="🔎 Buscar produto por SKU ou nome..." style="width:100%;" autocomplete="off">
                                        <div id="vd_resultados_produto_troca" style="display:none; margin-top:4px; border:1px solid #cbd5e1; border-radius:4px; max-height:140px; overflow-y:auto; background:#fff;"></div>
                                        <input type="text" name="motivo_troca" id="vd_motivo_troca" placeholder="Descrição da troca / pedido origem (obrigatório se > 0)" style="width:100%; margin-top:6px;">
                                        <div style="margin-top:6px; font-size:11.5px;">
                                            <label><input type="radio" name="troca_destino" value="loja" checked> 🏪 Troca pela Loja (Estoque ciente)</label>
                                            <label style="margin-left:8px;"><input type="radio" name="troca_destino" value="estoque"> 📦 Vai p/ Estoque (alertar conferência)</label>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        <tr>
                            <th><label for="vd_comprovantes" style="color:#1d4ed8;">📎 Comprovante / Extrato</label></th>
                            <td>
                                <input type="file" name="comprovantes_pagamento[]" id="vd_comprovantes" multiple accept=".jpg,.jpeg,.png,.webp,.pdf" style="max-width:100%;">
                                <p class="description">Opcional — JPG, PNG, WebP ou PDF (aceita vários arquivos).</p>
                            </td>
                        </tr>
                    </table>
                </div>
            </div>

            <hr>
            <div style="font-size:1.35em; text-align:right; line-height:1.8;">
                Total Líquido da Venda: <strong id="vd-total-pagar">R$ 0,00</strong><br>
                Total Recebido no Caixa: <strong id="vd-total-recebido">R$ 0,00</strong><br>
                Saldo: <strong id="vd-saldo">R$ 0,00</strong>
            </div>
            <input type="hidden" name="salvar_venda_direta_loja" value="1">
            <p class="submit" style="text-align:right;">
                <button type="button" id="btn-abrir-modal-vd" class="button button-primary button-hero" style="background:#7c3aed; border-color:#7c3aed; border-radius:6px;">
                    🏪 Registrar Venda Direta da Loja
                </button>
            </p>
        </form>

        <!-- MODAL PADRONIZADO DE CONFIRMAÇÃO — VENDA DIRETA -->
        <div id="sunday-modal-vd-confirm" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.62); z-index:999999; align-items:center; justify-content:center; backdrop-filter:blur(2px);">
            <div style="background:#fff; width:92%; max-width:500px; border-radius:12px; box-shadow:0 20px 45px rgba(0,0,0,0.28); overflow:hidden; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;">
                <div style="background:linear-gradient(135deg,#4c1d95 0%,#7c3aed 100%); color:#fff; padding:16px 20px; display:flex; justify-content:space-between; align-items:center;">
                    <div style="font-size:15px; font-weight:700;">🏪 Confirmar Venda Direta da Loja</div>
                    <button type="button" id="vd-modal-close" style="background:none; border:none; color:#ddd6fe; font-size:20px; cursor:pointer; line-height:1;">&times;</button>
                </div>
                <div style="padding:18px 20px; color:#1e293b; font-size:13px;">
                    <p style="margin:0 0 12px 0; color:#475569;">Revise o resumo abaixo antes de gravar definitivamente no caixa:</p>
                    <div id="vd-modal-resumo" style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:12px 14px; margin-bottom:14px; line-height:1.7;"></div>
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:14px;">
                        <div style="background:#f5f3ff; border:1px solid #ddd6fe; border-radius:8px; padding:10px 12px;">
                            <div style="font-size:10.5px; text-transform:uppercase; color:#6d28d9; font-weight:700;">Total Líquido</div>
                            <div id="vd-modal-total" style="font-size:17px; font-weight:800; color:#0f172a;">R$ 0,00</div>
                        </div>
                        <div style="background:#f0fdf4; border:1px solid #bbf7d0; border-radius:8px; padding:10px 12px;">
                            <div style="font-size:10.5px; text-transform:uppercase; color:#15803d; font-weight:700;">Recebido no Caixa</div>
                            <div id="vd-modal-pago" style="font-size:17px; font-weight:800; color:#15803d;">R$ 0,00</div>
                        </div>
                    </div>
                    <div style="text-align:right; font-size:13.5px; padding:8px 12px; background:#f8fafc; border-radius:6px; border:1px solid #e2e8f0;">
                        Saldo: <strong id="vd-modal-saldo" style="font-size:15px;">R$ 0,00</strong>
                    </div>
                </div>
                <div style="padding:12px 20px; background:#f8fafc; border-top:1px solid #e2e8f0; display:flex; justify-content:flex-end; gap:10px;">
                    <button type="button" id="vd-modal-voltar" class="button button-large">Voltar e Revisar</button>
                    <button type="button" id="vd-modal-confirmar" class="button button-primary button-large" style="background:#16a34a; border-color:#16a34a; font-weight:700;">✅ Confirmar e Gravar Venda</button>
                </div>
            </div>
        </div>

        <!-- MODAL PADRONIZADO DE AVISO — VENDA DIRETA -->
        <div id="sunday-modal-vd-aviso" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.62); z-index:999999; align-items:center; justify-content:center; backdrop-filter:blur(2px);">
            <div style="background:#fff; width:92%; max-width:440px; border-radius:12px; box-shadow:0 20px 45px rgba(0,0,0,0.28); overflow:hidden; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;">
                <div style="background:linear-gradient(135deg,#9a3412 0%,#d97706 100%); color:#fff; padding:15px 20px; display:flex; justify-content:space-between; align-items:center;">
                    <div id="vd-aviso-titulo" style="font-size:15px; font-weight:700;">⚠️ Atenção — Campo Obrigatório</div>
                    <button type="button" id="vd-aviso-close" style="background:none; border:none; color:#fef3c7; font-size:20px; cursor:pointer; line-height:1;">&times;</button>
                </div>
                <div style="padding:18px 20px; color:#1e293b; font-size:13.5px; line-height:1.6;">
                    <p id="vd-aviso-msg" style="margin:0;"></p>
                </div>
                <div style="padding:12px 20px; background:#f8fafc; border-top:1px solid #e2e8f0; display:flex; justify-content:flex-end;">
                    <button type="button" id="vd-aviso-ok" class="button button-primary button-large" style="background:#d97706; border-color:#d97706; font-weight:700;">Entendi, vou preencher</button>
                </div>
            </div>
        </div>

        <!-- MODAL PADRONIZADO DE CONFIRMAÇÃO — 7% DINHEIRO (VENDA DIRETA) -->
        <div id="sunday-modal-vd-7pct" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.62); z-index:999999; align-items:center; justify-content:center; backdrop-filter:blur(2px);">
            <div style="background:#fff; width:92%; max-width:460px; border-radius:12px; box-shadow:0 20px 45px rgba(0,0,0,0.28); overflow:hidden; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;">
                <div style="background:linear-gradient(135deg,#9a3412 0%,#d97706 100%); color:#fff; padding:15px 20px; display:flex; justify-content:space-between; align-items:center;">
                    <div style="font-size:15px; font-weight:700;">⚠️ Confirmar Desconto 7% em Dinheiro</div>
                    <button type="button" id="vd-7pct-close" style="background:none; border:none; color:#fef3c7; font-size:20px; cursor:pointer; line-height:1;">&times;</button>
                </div>
                <div style="padding:18px 20px; color:#1e293b; font-size:13.5px; line-height:1.6;">
                    <p style="margin:0;">Existem valores preenchidos em outras formas de pagamento. Aplicar <strong>7% em Dinheiro</strong> irá zerar os demais campos. Deseja continuar?</p>
                </div>
                <div style="padding:12px 20px; background:#f8fafc; border-top:1px solid #e2e8f0; display:flex; justify-content:flex-end; gap:10px;">
                    <button type="button" id="vd-7pct-cancel" class="button button-large">Cancelar</button>
                    <button type="button" id="vd-7pct-confirm" class="button button-primary button-large" style="background:#16a34a; border-color:#16a34a; font-weight:700;">✅ Aplicar 7% em Dinheiro</button>
                </div>
            </div>
        </div>
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const formVd = document.getElementById('form-venda-direta');
        const limpar = (v) => {
            if (!v) return 0;
            const n = parseFloat(v.replace('R$', '').trim().replace(/\./g, '').replace(',', '.'));
            return isNaN(n) ? 0 : n;
        };
        const fmt = (v) => Number(v).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
        const formatarInput = (el) => {
            let d = el.value.replace(/\D/g, '');
            el.value = (d === '' || parseInt(d, 10) === 0) ? fmt(0) : fmt(parseInt(d, 10) / 100);
        };
        const campos = document.querySelectorAll('.vd-calc');
        function recalcular() {
            const merc = limpar(document.getElementById('valor_mercadoria_direta').value);
            const desc = limpar(document.getElementById('desconto_direta').value);
            const fret = limpar(document.getElementById('frete_direta').value);
            const total = Math.max(0, merc - desc);
            const pago = ['vd_dinheiro','vd_credito','vd_debito','vd_pix','vd_boleto','vd_deposito','vd_cheque','vd_troca']
                .reduce((acc, id) => acc + limpar(document.getElementById(id).value), 0);
            const saldo = pago - total;
            document.getElementById('vd-total-pagar').innerText = fmt(total);
            document.getElementById('vd-total-recebido').innerText = fmt(pago);
            const elSaldo = document.getElementById('vd-saldo');
            if (saldo < -0.01) {
                elSaldo.innerText   = 'Falta receber: ' + fmt(Math.abs(saldo));
                elSaldo.style.color = '#b91c1c';
            } else if (saldo > 0.01) {
                elSaldo.innerText   = 'Troco: ' + fmt(saldo);
                elSaldo.style.color = '#1d4ed8';
            } else {
                elSaldo.innerText   = 'Quitado (' + fmt(0) + ')';
                elSaldo.style.color = '#15803d';
            }
        }
        campos.forEach(c => {
            formatarInput(c);
            c.addEventListener('input', () => { formatarInput(c); recalcular(); });
            c.addEventListener('blur', () => { formatarInput(c); recalcular(); });
        });
        recalcular();

        // Botão rápido 7% Dinheiro na Venda Direta
        const btnVd7 = document.getElementById('btn-vd-desconto-7');
        if (btnVd7) {
            btnVd7.addEventListener('click', function() {
                const elMerc   = document.getElementById('valor_mercadoria_direta');
                const elDesc   = document.getElementById('desconto_direta');
                const elMotivo = document.getElementById('motivo_desconto_direta');
                const elFrete  = document.getElementById('frete_direta');
                const elDin    = document.getElementById('vd_dinheiro');
                const vMerc    = limpar(elMerc.value);
                const vFrete   = limpar(elFrete.value);
                const elTrVd7  = document.getElementById('vd_troca');
                const vTroca7  = elTrVd7 ? limpar(elTrVd7.value) : 0;
                const baseVd7  = Math.max(0, vMerc - vTroca7);
                const desc7    = Math.round(baseVd7 * 0.07 * 100) / 100;
                const liq      = Math.max(0, Math.round((vMerc - vTroca7 - desc7) * 100) / 100);
                const aplicar7PctVd = () => {
                    outrasFormasVd.forEach(id => {
                        const el = document.getElementById(id);
                        if (el) el.value = fmt(0);
                    });

                    elDesc.value   = fmt(desc7);
                    elMotivo.value = 'Desconto 7% — Pagamento em Dinheiro';
                    elDin.value    = fmt(liq);
                    [elDesc, elMotivo, elDin].forEach(el => {
                        el.style.borderColor = '#16a34a';
                        el.style.boxShadow   = '0 0 0 2px rgba(22,163,74,0.25)';
                        setTimeout(() => { el.style.borderColor = ''; el.style.boxShadow = ''; }, 1400);
                    });
                    recalcular();
                };

                // Confirma via modal padronizado antes de zerar outras formas de pagamento na Venda Direta
                const outrasFormasVd = ['vd_credito','vd_debito','vd_pix','vd_boleto','vd_deposito','vd_cheque'];
                const temOutroValorVd = outrasFormasVd.some(id => {
                    const el = document.getElementById(id);
                    return el && limpar(el.value) > 0.009;
                });
                if (temOutroValorVd) {
                    const modalVd7 = document.getElementById('sunday-modal-vd-7pct');
                    const btnOkVd7 = document.getElementById('vd-7pct-confirm');
                    const btnCancelVd7 = document.getElementById('vd-7pct-cancel');
                    const btnCloseVd7 = document.getElementById('vd-7pct-close');
                    if (modalVd7 && btnOkVd7) {
                        const fecharVd7 = () => { modalVd7.style.display = 'none'; };
                        btnOkVd7.onclick = () => { fecharVd7(); aplicar7PctVd(); };
                        if (btnCancelVd7) btnCancelVd7.onclick = fecharVd7;
                        if (btnCloseVd7) btnCloseVd7.onclick = fecharVd7;
                        modalVd7.onclick = (ev) => { if (ev.target === modalVd7) fecharVd7(); };
                        modalVd7.style.display = 'flex';
                        return;
                    }
                }

                aplicar7PctVd();
            });
        }

        // Atalho rápido: Botão = Saldo na Venda Direta
        document.querySelectorAll('.btn-vd-preencher-saldo').forEach(btn => {
            btn.addEventListener('click', function() {
                const targetId = this.getAttribute('data-target');
                const targetEl = document.getElementById(targetId);
                if (!targetEl) return;

                const vMerc  = limpar(document.getElementById('valor_mercadoria_direta').value);
                const vDesc  = limpar(document.getElementById('desconto_direta').value);
                const vFrete = limpar(document.getElementById('frete_direta').value);
                const totalPagar = Math.max(0, Math.round((vMerc - vDesc + vFrete) * 100) / 100);

                const todosInputs = ['vd_dinheiro', 'vd_credito', 'vd_debito', 'vd_pix', 'vd_boleto', 'vd_deposito', 'vd_cheque', 'vd_troca'];
                let somaOutros = 0;
                todosInputs.forEach(id => {
                    if (id !== targetId) {
                        const el = document.getElementById(id);
                        if (el) somaOutros += limpar(el.value);
                    }
                });

                const saldoRestante = Math.max(0, Math.round((totalPagar - somaOutros) * 100) / 100);
                targetEl.value = fmt(saldoRestante);
                targetEl.style.borderColor = '#0284c7';
                targetEl.style.boxShadow   = '0 0 0 2px rgba(2,132,199,0.25)';
                setTimeout(() => { targetEl.style.borderColor = ''; targetEl.style.boxShadow = ''; }, 1200);

                recalcular();
            });
        });

        // Modais padronizados da Venda Direta
        const vdModal    = document.getElementById('sunday-modal-vd-confirm');
        const vdAviso    = document.getElementById('sunday-modal-vd-aviso');
        let vdFoco       = null;
        const abrirAviso = (titulo, msg, campo) => {
            document.getElementById('vd-aviso-titulo').innerText = titulo;
            document.getElementById('vd-aviso-msg').innerHTML    = msg;
            vdFoco = campo;
            vdAviso.style.display = 'flex';
        };
        const fecharAviso = () => {
            vdAviso.style.display = 'none';
            if (vdFoco) {
                vdFoco.focus();
                vdFoco.style.borderColor = '#d97706';
                vdFoco.style.boxShadow   = '0 0 0 2px rgba(217,119,6,0.25)';
            }
        };
        document.getElementById('vd-aviso-ok').onclick    = fecharAviso;
        document.getElementById('vd-aviso-close').onclick = fecharAviso;
        document.getElementById('vd-modal-close').onclick  = () => { vdModal.style.display = 'none'; };
        document.getElementById('vd-modal-voltar').onclick = () => { vdModal.style.display = 'none'; };

        const elVdBuscaPecas = document.getElementById('vd_busca_produto_pecas');
        const elVdResPecas   = document.getElementById('vd_resultados_produto_pecas');
        if (elVdBuscaPecas && elVdResPecas) {
            let tVdPecas = null;
            const nVdPecas = <?php echo wp_json_encode( wp_create_nonce( 'sunday_buscar_produto_troca' ) ); ?>;
            elVdBuscaPecas.addEventListener('input', function() {
                clearTimeout(tVdPecas);
                const q = this.value.trim();
                if (q.length < 2) { elVdResPecas.style.display = 'none'; elVdResPecas.innerHTML = ''; return; }
                tVdPecas = setTimeout(() => {
                    fetch(ajaxurl + '?action=sunday_buscar_produto_troca&_ajax_nonce=' + encodeURIComponent(nVdPecas) + '&q=' + encodeURIComponent(q))
                        .then(r => r.json())
                        .then(resp => {
                            elVdResPecas.innerHTML = '';
                            if (!resp.success || !resp.data || !resp.data.length) {
                                elVdResPecas.innerHTML = '<div style="padding:6px 8px; color:#64748b; font-size:12px;">Nenhum produto encontrado.</div>';
                                elVdResPecas.style.display = 'block';
                                return;
                            }
                            resp.data.forEach(item => {
                                const row = document.createElement('div');
                                row.style.cssText = 'padding:6px 8px; cursor:pointer; border-bottom:1px solid #f1f5f9; font-size:12px;';
                                row.textContent = (item.sku ? '[' + item.sku + '] ' : '') + item.nome + ' — ' + fmt(item.preco);
                                row.onmouseenter = () => { row.style.background = '#f5f3ff'; };
                                row.onmouseleave = () => { row.style.background = '#fff'; };
                                row.onclick = () => {
                                    const elV = document.getElementById('valor_mercadoria_direta');
                                    const elD = document.getElementById('desc_pecas');
                                    if (elV) elV.value = fmt(limpar(elV.value) + Number(item.preco || 0));
                                    const labelItem = (item.sku ? 'SKU ' + item.sku + ' — ' : '') + item.nome;
                                    if (elD) elD.value = elD.value.trim() ? (elD.value.trim() + ' + ' + labelItem) : labelItem;
                                    elVdResPecas.style.display = 'none';
                                    elVdBuscaPecas.value = '';
                                    recalcular();
                                };
                                elVdResPecas.appendChild(row);
                            });
                            elVdResPecas.style.display = 'block';
                        });
                }, 280);
            });
        }
        const btnVdLimparTr = document.getElementById('btn-vd-limpar-troca');
        if (btnVdLimparTr) {
            btnVdLimparTr.addEventListener('click', function() {
                const elT = document.getElementById('vd_troca');
                const elM = document.getElementById('vd_motivo_troca');
                const elB = document.getElementById('vd_busca_produto_troca');
                if (elT) elT.value = fmt(0);
                if (elM) elM.value = '';
                if (elB) elB.value = '';
                recalcular();
            });
        }
        const elVdBuscaTr = document.getElementById('vd_busca_produto_troca');
        const elVdResTr   = document.getElementById('vd_resultados_produto_troca');
        if (elVdBuscaTr && elVdResTr) {
            let tVdTr = null;
            const nVdTr = <?php echo wp_json_encode( wp_create_nonce( 'sunday_buscar_produto_troca' ) ); ?>;
            elVdBuscaTr.addEventListener('input', function() {
                clearTimeout(tVdTr);
                const q = this.value.trim();
                if (q.length < 2) { elVdResTr.style.display = 'none'; elVdResTr.innerHTML = ''; return; }
                tVdTr = setTimeout(() => {
                    fetch(ajaxurl + '?action=sunday_buscar_produto_troca&_ajax_nonce=' + encodeURIComponent(nVdTr) + '&q=' + encodeURIComponent(q))
                        .then(r => r.json())
                        .then(resp => {
                            elVdResTr.innerHTML = '';
                            if (!resp.success || !resp.data || !resp.data.length) {
                                elVdResTr.innerHTML = '<div style="padding:6px 8px; color:#64748b; font-size:12px;">Nenhum produto encontrado.</div>';
                                elVdResTr.style.display = 'block';
                                return;
                            }
                            resp.data.forEach(item => {
                                const row = document.createElement('div');
                                row.style.cssText = 'padding:6px 8px; cursor:pointer; border-bottom:1px solid #f1f5f9; font-size:12px;';
                                row.textContent = (item.sku ? '[' + item.sku + '] ' : '') + item.nome + ' — ' + fmt(item.preco);
                                row.onmouseenter = () => { row.style.background = '#f0f9ff'; };
                                row.onmouseleave = () => { row.style.background = '#fff'; };
                                row.onclick = () => {
                                    const elT = document.getElementById('vd_troca');
                                    const elM = document.getElementById('vd_motivo_troca');
                                    if (elT) elT.value = fmt(limpar(elT.value) + Number(item.preco || 0));
                                    const labelItem = (item.sku ? 'SKU ' + item.sku + ' — ' : '') + item.nome;
                                    if (elM) elM.value = elM.value.trim() ? (elM.value.trim() + ' + ' + labelItem) : labelItem;
                                    elVdResTr.style.display = 'none';
                                    elVdBuscaTr.value = '';
                                    recalcular();
                                };
                                elVdResTr.appendChild(row);
                            });
                            elVdResTr.style.display = 'block';
                        });
                }, 280);
            });
        }
        document.getElementById('btn-abrir-modal-vd').addEventListener('click', function() {
            const elCli  = document.getElementById('cliente_nome');
            const elMerc = document.getElementById('valor_mercadoria_direta');
            const elDesc = document.getElementById('desconto_direta');
            const elMot  = document.getElementById('motivo_desconto_direta');
            if (!elCli.value.trim()) {
                abrirAviso('👤 Informe o Nome do Cliente', 'Preencha o campo <strong>Cliente</strong> antes de registrar a Venda Direta.', elCli);
                return;
            }
            if (limpar(elMerc.value) <= 0) {
                abrirAviso('🏪 Valor da Mercadoria Obrigatório', 'Informe um <strong>Valor Mercadoria (R$)</strong> maior que R$ 0,00.', elMerc);
                return;
            }
            const vDesc = limpar(elDesc.value);
            if (vDesc > 0 && !elMot.value.trim()) {
                abrirAviso('🏷️ Motivo do Desconto Obrigatório', 'Para manter a auditoria entre os setores, informe o <strong>Motivo do Desconto</strong> antes de prosseguir.', elMot);
                return;
            }
            const vMercVd   = limpar(elMerc.value);
            const vFretVd   = limpar(document.getElementById('frete_direta').value);
            const maxDescVd = Math.max(0, Math.round((vMercVd + vFretVd) * 100) / 100);
            if (vDesc > maxDescVd + 0.005) {
                abrirAviso('🏷️ Desconto Acima do Limite', 'O <strong>Desconto</strong> (' + fmt(vDesc) + ') não pode ultrapassar o valor total da venda (' + fmt(maxDescVd) + ').', elDesc);
                return;
            }
            const elVdTroca = document.getElementById('vd_troca');
            const elVdMotTr = document.getElementById('vd_motivo_troca');
            if (elVdTroca && limpar(elVdTroca.value) > 0 && elVdMotTr && !elVdMotTr.value.trim()) {
                abrirAviso('🔄 Descrição da Troca Obrigatória', 'Informe a <strong>Descrição da Troca / Pedido de Origem</strong> antes de finalizar.', elVdMotTr);
                return;
            }
            const vDep  = limpar(document.getElementById('vd_deposito').value);
            const iDep  = document.querySelector('#form-venda-direta input[name="pagto_deposito_inst"]:checked');
            if (vDep > 0 && !iDep) {
                abrirAviso('🏦 Selecione o Banco do Depósito', 'Como há valor em <strong>Depósito Bancário</strong>, selecione <strong>Bradesco</strong> ou <strong>Itaú</strong>.', null);
                return;
            }

            const escHtml = (s) => String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
            let linhas = ['<div><strong>👤 Cliente:</strong> ' + escHtml(elCli.value.trim()) + '</div>'];
            linhas.push('<div style="color:#6d28d9;"><strong>🏪 Mercadoria da Loja:</strong> ' + fmt(limpar(elMerc.value)) + '</div>');
            if (vDesc > 0) linhas.push('<div style="color:#b91c1c;"><strong>🏷️ Desconto:</strong> -' + fmt(vDesc) + ' <em>(' + escHtml(elMot.value.trim()) + ')</em></div>');
            const vFret = limpar(document.getElementById('frete_direta').value);
            if (vFret > 0) linhas.push('<div><strong>🚚 Frete:</strong> +' + fmt(vFret) + '</div>');

            [['vd_dinheiro','💵 Dinheiro'],['vd_credito','💳 Crédito'],['vd_debito','💳 Débito'],['vd_pix','💠 Pix'],['vd_boleto','🧾 Boleto'],['vd_deposito','🏦 Depósito ('+(iDep?iDep.value:'')+')'],['vd_cheque','📄 Cheque'],['vd_troca','🔄 Troca de Mercadoria']].forEach(([id, lbl]) => {
                const v = limpar(document.getElementById(id).value);
                if (v > 0) linhas.push('<div><strong>' + lbl + ':</strong> ' + fmt(v) + '</div>');
            });
            const compEl = document.getElementById('vd_comprovantes');
            if (compEl && compEl.files && compEl.files.length > 0) {
                linhas.push('<div style="color:#1d4ed8;"><strong>📎 Comprovante(s):</strong> ' + compEl.files.length + ' arquivo(s)</div>');
            }

            document.getElementById('vd-modal-resumo').innerHTML = linhas.join('');
            document.getElementById('vd-modal-total').innerText  = document.getElementById('vd-total-pagar').innerText;
            document.getElementById('vd-modal-pago').innerText   = document.getElementById('vd-total-recebido').innerText;
            const ms = document.getElementById('vd-modal-saldo');
            ms.innerText   = document.getElementById('vd-saldo').innerText;
            ms.style.color = document.getElementById('vd-saldo').style.color;
            vdModal.style.display = 'flex';
        });

        document.getElementById('vd-modal-confirmar').addEventListener('click', function() {
            this.disabled = true;
            this.innerText = 'Gravando...';
            formVd.submit();
        });

        // Fechamento de Modais com ESC e Clique no Backdrop na Venda Direta (P3-2)
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape' || e.keyCode === 27) {
                const modais = document.querySelectorAll('#sunday-modal-vd-confirm, #sunday-modal-vd-aviso');
                modais.forEach(m => {
                    if (m && m.style.display !== 'none') {
                        m.style.display = 'none';
                    }
                });
            }
        });

        document.querySelectorAll('#sunday-modal-vd-confirm, #sunday-modal-vd-aviso').forEach(m => {
            m.addEventListener('click', function(e) {
                if (e.target === m) {
                    m.style.display = 'none';
                }
            });
        });
    });
    </script>
    <?php
}

/**
 * 16. RETIFICAÇÃO AUDITADA DE PAGAMENTOS (Para corrigir erros de digitação, ex: Boleto -> Depósito)
 * Grava histórico completo ANTES -> DEPOIS + Motivo obrigatório nas notas de auditoria do pedido.
 */
function renderizar_pagina_retificar_pagamento_diaadia() {
    if ( ! current_user_can( 'edit_shop_orders' ) ) {
        wp_die( 'Acesso negado.' );
    }
    $usuario_atual = wp_get_current_user();
    if ( sunday_usuario_eh_apenas_estoque( $usuario_atual ) ) {
        wp_die( '🔒 Segregação de Funções: O perfil Estoque não realiza retificações financeiras de caixa.', 'Acesso Restrito', array( 'response' => 403, 'back_link' => true ) );
    }

    $pedido_id = intval( $_REQUEST['pedido_id'] ?? 0 );
    $pedido    = wc_get_order( $pedido_id );
    if ( ! $pedido || ! verificar_permissao_visualizacao_pedido_diaadia( $pedido, $usuario_atual ) ) {
        wp_die( '🔒 Pedido não encontrado ou você não tem permissão para retificar pedido de outra loja.', 'Acesso Negado', array( 'response' => 403, 'back_link' => true ) );
    }
    if ( ! in_array( $pedido->get_status(), array( 'completed', 'pago-aguardando-r' ), true ) ) {
        wp_die( '🔒 Bloqueio de Segurança: Apenas pedidos com status "Concluído" ou "Pago parcialmente" podem ser retificados por esta tela.', 'Status Inválido para Retificação', array( 'response' => 403, 'back_link' => true ) );
    }
    if ( ! sunday_usuario_tem_visao_global_financeiro( $usuario_atual ) && ! sunday_pedido_no_mes_atual( $pedido ) ) {
        wp_die( '🔒 Fechamento Mensal Sunday: Lojas podem retificar apenas pedidos do mês atual. Para corrigir pedidos de meses anteriores, solicite à Gerência/Administração (Domingo, Ornella ou Admin).', 'Mês Fechado para Retificação', array( 'response' => 403, 'back_link' => true ) );
    }

    // --- PROCESSAMENTO DA RETIFICAÇÃO ---
    sunday_exibir_erro_prg_transient();
    if ( empty( $GLOBALS['sunday_prg_handled'] ) && isset( $_POST['confirmar_retificacao_pagamento'] ) ) {
        if ( sunday_executar_handler_prg( function() use ( $usuario_atual, $pedido ) { return sunday_processar_post_retificacao_diaadia( $usuario_atual, $pedido ); } ) ) { return; }
    }

    // Pré-carrega os valores atuais para facilitar a correção
    $pagamentos_atuais = listar_pagamentos_de_pedido_diaadia( $pedido_id );
    $vals = array( 'Dinheiro' => 0, 'Crédito' => 0, 'Débito' => 0, 'Pix' => 0, 'Boleto' => 0, 'Depósito_Bradesco' => 0, 'Depósito_Itau' => 0, 'Cheque' => 0, 'Troca de Mercadoria' => 0 );
    foreach ( $pagamentos_atuais as $pg ) {
        $f = $pg['forma_pagamento'] ?? '';
        if ( $f === 'Depósito' ) {
            $inst = $pg['instituicao'] ?? '';
            if ( $inst === 'Bradesco' ) {
                $vals['Depósito_Bradesco'] += (float) ( $pg['valor'] ?? 0 );
            } elseif ( $inst === 'Itaú' ) {
                $vals['Depósito_Itau'] += (float) ( $pg['valor'] ?? 0 );
            } else {
                $vals['Depósito_Bradesco'] += (float) ( $pg['valor'] ?? 0 );
            }
        } elseif ( isset( $vals[ $f ] ) ) {
            $vals[ $f ] += (float) ( $pg['valor'] ?? 0 );
        }
    }
    $total_pedido      = (float) $pedido->get_total();
    $desconto_atual    = sunday_obter_total_desconto_acerto( $pedido );
    $valor_sem_desconto = $total_pedido + $desconto_atual;
    $resumo_atual      = sunday_obter_texto_resumo_pagamentos( $pedido_id );
    $cliente_manual      = get_post_meta( $pedido_id, '_cliente_manual', true );
    $motivo_troca_atual  = (string) get_post_meta( $pedido_id, '_motivo_troca_mercadoria', true );
    $troca_destino_atual = ( (string) get_post_meta( $pedido_id, '_troca_destino', true ) === 'loja' ) ? 'loja' : 'estoque';
    ?>
    <div class="wrap">
        <h1>✏️ Corrigir / Retificar Pagamento — Pedido #<?php echo esc_html( $pedido->get_order_number() ); ?></h1>
        <p><a href="<?php echo esc_url( admin_url( 'admin.php?page=financeiro-loja' ) ); ?>" class="button">&larr; Voltar para o Financeiro</a></p>

        <div style="background:#eff6ff; border:1px solid #bfdbfe; border-left:4px solid #2563eb; padding:12px 16px; border-radius:6px; margin:12px 0;">
            <strong>Cliente:</strong> <?php echo esc_html( $cliente_manual ?: $pedido->get_formatted_billing_full_name() ); ?> &nbsp;|&nbsp;
            <strong>Valor do Pedido:</strong> R$ <?php echo number_format( $total_pedido, 2, ',', '.' ); ?><br>
            <strong>Registro Atual no Sistema:</strong> <span style="color:#1e40af; font-weight:700;"><?php echo esc_html( $resumo_atual ); ?></span>
        </div>

        <form method="post" id="form-retificar" enctype="multipart/form-data" style="background:#fff; padding:20px; border:1px solid #cbd5e1; border-radius:8px;">
            <?php wp_nonce_field( 'retificar_pagamento_action', 'retificar_pagamento_nonce' ); ?>
            <input type="hidden" name="pedido_id" value="<?php echo esc_attr( $pedido_id ); ?>">
            <input type="hidden" name="confirmar_retificacao_pagamento" value="1">

            <div style="display:flex; gap:30px; flex-wrap:wrap; align-items:flex-start;">
                <div style="flex:1; min-width:300px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                        <h3 style="margin:0;">1. Informe as Formas de Pagamento Corretas</h3>
                        <button type="button" id="btn-zerar-ret-pagtos" class="button button-small" style="color:#b91c1c; border-color:#fca5a5; background:#fef2f2; font-weight:600;">
                            🔄 Zerar Formas de Pagamento
                        </button>
                    </div>
                    <p class="description" style="margin-top:6px;">Ajuste abaixo os valores corretos (dica: clique em <strong>🔄 Zerar Formas de Pagamento</strong> para limpar o lançamento antigo em 1 clique).</p>
                    <table class="form-table">
                        <tr><th><label for="ret_dinheiro">💵 Dinheiro</label></th><td><div style="display:flex; gap:6px; align-items:center;"><input type="text" name="pagto_dinheiro" id="ret_dinheiro" value="<?php echo esc_attr( number_format( $vals['Dinheiro'], 2, ',', '.' ) ); ?>" class="ret-calc"><button type="button" class="button btn-ret-saldo" data-target="ret_dinheiro" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante">= Saldo</button></div></td></tr>
                        <tr><th><label for="ret_credito">💳 Cartão de Crédito</label></th><td><div style="display:flex; gap:6px; align-items:center;"><input type="text" name="pagto_credito" id="ret_credito" value="<?php echo esc_attr( number_format( $vals['Crédito'], 2, ',', '.' ) ); ?>" class="ret-calc"><button type="button" class="button btn-ret-saldo" data-target="ret_credito" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante">= Saldo</button></div></td></tr>
                        <tr><th><label for="ret_debito">💳 Cartão de Débito</label></th><td><div style="display:flex; gap:6px; align-items:center;"><input type="text" name="pagto_debito" id="ret_debito" value="<?php echo esc_attr( number_format( $vals['Débito'], 2, ',', '.' ) ); ?>" class="ret-calc"><button type="button" class="button btn-ret-saldo" data-target="ret_debito" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante">= Saldo</button></div></td></tr>
                        <tr><th><label for="ret_pix">💠 Pix</label></th><td><div style="display:flex; gap:6px; align-items:center;"><input type="text" name="pagto_pix" id="ret_pix" value="<?php echo esc_attr( number_format( $vals['Pix'], 2, ',', '.' ) ); ?>" class="ret-calc"><button type="button" class="button btn-ret-saldo" data-target="ret_pix" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante">= Saldo</button></div></td></tr>
                        <tr><th><label for="ret_boleto">🧾 Boleto Bancário</label></th><td><div style="display:flex; gap:6px; align-items:center;"><input type="text" name="pagto_boleto" id="ret_boleto" value="<?php echo esc_attr( number_format( $vals['Boleto'], 2, ',', '.' ) ); ?>" class="ret-calc"><button type="button" class="button btn-ret-saldo" data-target="ret_boleto" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante">= Saldo</button></div></td></tr>
                        <tr><th><label for="ret_deposito_bradesco">🏦 Depósito (Bradesco)</label></th><td><div style="display:flex; gap:6px; align-items:center;"><input type="text" name="pagto_deposito_bradesco" id="ret_deposito_bradesco" value="<?php echo esc_attr( number_format( $vals['Depósito_Bradesco'], 2, ',', '.' ) ); ?>" class="ret-calc"><button type="button" class="button btn-ret-saldo" data-target="ret_deposito_bradesco" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante">= Saldo</button></div></td></tr>
                        <tr><th><label for="ret_deposito_itau">🏦 Depósito (Itaú)</label></th><td><div style="display:flex; gap:6px; align-items:center;"><input type="text" name="pagto_deposito_itau" id="ret_deposito_itau" value="<?php echo esc_attr( number_format( $vals['Depósito_Itau'], 2, ',', '.' ) ); ?>" class="ret-calc"><button type="button" class="button btn-ret-saldo" data-target="ret_deposito_itau" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante">= Saldo</button></div></td></tr>
                        <tr><th><label for="ret_cheque">📄 Cheque</label></th><td><div style="display:flex; gap:6px; align-items:center;"><input type="text" name="pagto_cheque" id="ret_cheque" value="<?php echo esc_attr( number_format( $vals['Cheque'], 2, ',', '.' ) ); ?>" class="ret-calc"><button type="button" class="button btn-ret-saldo" data-target="ret_cheque" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#f0f9ff; border-color:#bae6fd;" title="Preencher com o saldo restante">= Saldo</button></div></td></tr>
                        <tr><th><label for="ret_troca" style="color:#0369a1;">🔄 Troca de Mercadoria</label></th><td><div style="display:flex; gap:6px; align-items:center;"><input type="text" name="pagto_troca" id="ret_troca" value="<?php echo esc_attr( number_format( $vals['Troca de Mercadoria'], 2, ',', '.' ) ); ?>" class="ret-calc" style="border-color:#38bdf8;"><button type="button" class="button btn-ret-saldo" data-target="ret_troca" style="font-size:11px; padding:2px 8px; font-weight:700; height:30px; color:#0369a1; background:#e0f2fe; border-color:#7dd3fc;" title="Preencher com o saldo restante">= Saldo</button></div></td></tr>
                        <tr id="ret-box-troca-detalhes" style="display:<?php echo $vals['Troca de Mercadoria'] > 0.005 ? 'table-row' : 'none'; ?>; background:#f0f9ff;">
                            <th><label for="ret_motivo_troca" style="color:#0369a1;">📝 Peça / Origem da Troca</label></th>
                            <td>
                                <textarea name="motivo_troca" id="ret_motivo_troca" rows="2" placeholder="Ex: Troca de 1 Brinco Argola (pedido #11980)" style="width:100%; border-color:#7dd3fc;"><?php echo esc_textarea( $motivo_troca_atual ); ?></textarea>
                                <div style="margin-top:6px; font-size:12px;">
                                    <strong>Destino da peça:</strong>
                                    <label style="margin-left:8px;"><input type="radio" name="troca_destino" value="estoque" <?php checked( $troca_destino_atual, 'estoque' ); ?>> 📦 Vai para o Estoque (notificar conferência)</label>
                                    <label style="margin-left:10px;"><input type="radio" name="troca_destino" value="loja" <?php checked( $troca_destino_atual, 'loja' ); ?>> 🏪 Troca pela Loja (apenas ciência)</label>
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="ret_comprovantes" style="color:#1d4ed8;">📎 Anexar Comprovante</label></th>
                            <td>
                                <input type="file" name="comprovantes_pagamento[]" id="ret_comprovantes" multiple accept=".jpg,.jpeg,.png,.webp,.pdf" style="max-width:100%;">
                                <p class="description">Opcional — adicione novos comprovantes ou extratos (JPG, PNG, WebP ou PDF).</p>
                                <?php echo sunday_renderizar_badges_comprovantes( $pedido_id ); ?>
                            </td>
                        </tr>
                    </table>
                </div>

                <div style="flex:1; min-width:300px;">
                    <h3>2. Corrigir Desconto Comercial (Opcional)</h3>
                    <table class="form-table" style="margin-top:0;">
                        <tr>
                            <th style="width:170px;"><label for="ret_desconto" style="color:#b91c1c;">🏷️ (-) Desconto (R$)</label></th>
                            <td>
                                <input type="text" name="ret_desconto" id="ret_desconto" value="<?php echo esc_attr( number_format( $desconto_atual, 2, ',', '.' ) ); ?>" class="ret-calc">
                                <p class="description">Desconto atual: <strong>R$ <?php echo number_format( $desconto_atual, 2, ',', '.' ); ?></strong>. Zere ou ajuste se precisar corrigir.<?php if ( $pedido->get_status() === 'completed' && ! sunday_usuario_tem_visao_global_financeiro( $usuario_atual ) ) : ?> <span style="color:#b45309;">(Em pedidos Concluídos, o perfil Loja pode reduzir/zerar o desconto, mas não aumentar.)</span><?php endif; ?></p>
                            </td>
                        </tr>
                    </table>

                    <h3 style="margin-top:16px;">3. Justificativa / Motivo da Alteração (Obrigatório)</h3>
                    <p class="description">🛡️ <em>Por segurança, o sistema gravará nas Notas de Auditoria do pedido como estava <strong>Antes</strong>, como ficou <strong>Depois</strong>, seu nome e o motivo abaixo.</em></p>
                    <textarea name="motivo_retificacao" id="motivo_retificacao" rows="5" required placeholder="Ex: Erro de digitação no caixa — cliente pagou via Depósito Itaú e não Boleto Bancário." style="width:100%; margin-top:8px;"></textarea>

                    <div style="margin-top:16px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:14px; text-align:right; font-size:14px; line-height:1.8;">
                        Valor Bruto (sem desconto): <strong>R$ <?php echo number_format( $valor_sem_desconto, 2, ',', '.' ); ?></strong><br>
                        Novo Valor Líquido do Pedido: <strong id="ret-liquido" style="color:#0369a1;">R$ <?php echo number_format( $total_pedido, 2, ',', '.' ); ?></strong><br>
                        Novo Total Pago Informado: <strong id="ret-total-pago">R$ 0,00</strong><br>
                        Diferença / Saldo: <strong id="ret-saldo">R$ 0,00</strong>
                    </div>
                </div>
            </div>

            <p class="submit" style="text-align:right; margin-top:16px;">
                <button type="button" id="btn-abrir-modal-ret" class="button button-primary button-hero" style="background:#2563eb; border-color:#2563eb; border-radius:6px;">
                    ✏️ Salvar Retificação Auditada
                </button>
            </p>
        </form>

        <!-- MODAL MODERNO DE CONFIRMAÇÃO DA RETIFICAÇÃO -->
        <div id="sunday-modal-ret" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.62); z-index:999999; align-items:center; justify-content:center; backdrop-filter:blur(2px);">
            <div style="background:#fff; width:92%; max-width:500px; border-radius:12px; box-shadow:0 20px 45px rgba(0,0,0,0.28); overflow:hidden;">
                <div style="background:linear-gradient(135deg,#1e3a8a 0%,#2563eb 100%); color:#fff; padding:16px 20px; font-size:15px; font-weight:700;">
                    ✏️ Confirmar Retificação de Pagamento (#<?php echo esc_html( $pedido->get_order_number() ); ?>)
                </div>
                <div style="padding:18px 20px; font-size:13px; color:#1e293b; line-height:1.6;">
                    <div style="margin-bottom:10px;"><strong>ANTES:</strong> <span style="color:#64748b;"><?php echo esc_html( $resumo_atual ); ?></span></div>
                    <div style="margin-bottom:10px;"><strong>DEPOIS:</strong> <span id="modal-ret-depois" style="color:#15803d; font-weight:700;"></span></div>
                    <div style="background:#fffbeb; border:1px solid #fde68a; padding:10px; border-radius:6px; font-size:12px;">
                        <strong>Motivo gravado na auditoria:</strong> <span id="modal-ret-motivo"></span>
                    </div>
                </div>
                <div style="padding:12px 20px; background:#f8fafc; border-top:1px solid #e2e8f0; display:flex; justify-content:flex-end; gap:10px;">
                    <button type="button" id="btn-ret-voltar" class="button button-large">Voltar</button>
                    <button type="button" id="btn-ret-confirmar" class="button button-primary button-large" style="background:#2563eb; border-color:#2563eb; font-weight:700;">✅ Confirmar Retificação</button>
                </div>
            </div>
        </div>

        <!-- MODAL PADRONIZADO DE AVISO DA RETIFICAÇÃO -->
        <div id="sunday-modal-ret-aviso" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.62); z-index:999999; align-items:center; justify-content:center; backdrop-filter:blur(2px);">
            <div style="background:#fff; width:92%; max-width:440px; border-radius:12px; box-shadow:0 20px 45px rgba(0,0,0,0.28); overflow:hidden; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;">
                <div style="background:linear-gradient(135deg,#9a3412 0%,#d97706 100%); color:#fff; padding:15px 20px; display:flex; justify-content:space-between; align-items:center;">
                    <div id="ret-aviso-titulo" style="font-size:15px; font-weight:700;">⚠️ Atenção — Campo Obrigatório</div>
                    <button type="button" id="ret-aviso-close" style="background:none; border:none; color:#fef3c7; font-size:20px; cursor:pointer; line-height:1;">&times;</button>
                </div>
                <div style="padding:18px 20px; color:#1e293b; font-size:13.5px; line-height:1.6;">
                    <p id="ret-aviso-msg" style="margin:0;"></p>
                </div>
                <div style="padding:12px 20px; background:#f8fafc; border-top:1px solid #e2e8f0; display:flex; justify-content:flex-end;">
                    <button type="button" id="ret-aviso-ok" class="button button-primary button-large" style="background:#d97706; border-color:#d97706; font-weight:700;">Entendi, vou preencher</button>
                </div>
            </div>
        </div>
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const valorSemDesconto = <?php echo json_encode( (float) $valor_sem_desconto ); ?>;
        const statusOriginal   = <?php echo json_encode( (string) $pedido->get_status() ); ?>;
        const ehVisaoGlobal    = <?php echo json_encode( (bool) sunday_usuario_tem_visao_global_financeiro( $usuario_atual ) ); ?>;
        const descontoOriginal = <?php echo json_encode( (float) $desconto_atual ); ?>;
        const limpar = (v) => {
            if (!v) return 0;
            const n = parseFloat(v.replace('R$', '').trim().replace(/\./g, '').replace(',', '.'));
            return isNaN(n) ? 0 : n;
        };
        const fmt = (v) => Number(v).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
        const fmtInput = (el) => {
            let d = el.value.replace(/\D/g, '');
            el.value = (d === '' || parseInt(d, 10) === 0) ? fmt(0) : fmt(parseInt(d, 10) / 100);
        };
        const campos = document.querySelectorAll('.ret-calc');
        function calc() {
            const descNovo = limpar(document.getElementById('ret_desconto').value);
            const liquido  = Math.max(0, valorSemDesconto - descNovo);
            const pago = ['ret_dinheiro','ret_credito','ret_debito','ret_pix','ret_boleto','ret_deposito_bradesco','ret_deposito_itau','ret_cheque','ret_troca']
                .reduce((a, id) => a + limpar(document.getElementById(id).value), 0);
            const saldo = pago - liquido;
            document.getElementById('ret-liquido').innerText = fmt(liquido);
            document.getElementById('ret-total-pago').innerText = fmt(pago);
            const elS = document.getElementById('ret-saldo');
            if (saldo < -0.01) {
                elS.innerText = 'Falta receber: ' + fmt(Math.abs(saldo));
                elS.style.color = '#b91c1c';
            } else if (saldo > 0.01) {
                elS.innerText = 'Troco / Excedente: ' + fmt(saldo);
                elS.style.color = '#1d4ed8';
            } else {
                elS.innerText = 'Quitado (' + fmt(0) + ')';
                elS.style.color = '#15803d';
            }
            const boxTrocaRet = document.getElementById('ret-box-troca-detalhes');
            if (boxTrocaRet) {
                const vTrocaRet = limpar(document.getElementById('ret_troca').value);
                boxTrocaRet.style.display = vTrocaRet > 0.005 ? 'table-row' : 'none';
            }
        }
        campos.forEach(c => {
            fmtInput(c);
            c.addEventListener('input', () => { fmtInput(c); calc(); });
            c.addEventListener('blur', () => { fmtInput(c); calc(); });
        });
        const btnZerarRet = document.getElementById('btn-zerar-ret-pagtos');
        if (btnZerarRet) {
            btnZerarRet.addEventListener('click', () => {
                ['ret_dinheiro','ret_credito','ret_debito','ret_pix','ret_boleto','ret_deposito_bradesco','ret_deposito_itau','ret_cheque','ret_troca'].forEach(id => {
                    const el = document.getElementById(id);
                    if (el) el.value = fmt(0);
                });
                calc();
                const elDin = document.getElementById('ret_dinheiro');
                if (elDin) elDin.focus();
            });
        }
        calc();

        // Atalho rápido: Botão = Saldo na Retificação (P3-1)
        document.querySelectorAll('.btn-ret-saldo').forEach(btn => {
            btn.addEventListener('click', function() {
                const targetId = this.getAttribute('data-target');
                const targetEl = document.getElementById(targetId);
                if (!targetEl) return;
                const descNovo = limpar(document.getElementById('ret_desconto').value);
                const liquido  = Math.max(0, valorSemDesconto - descNovo);
                const todos = ['ret_dinheiro','ret_credito','ret_debito','ret_pix','ret_boleto','ret_deposito_bradesco','ret_deposito_itau','ret_cheque','ret_troca'];
                let somaOutros = 0;
                todos.forEach(id => {
                    if (id !== targetId) {
                        somaOutros += limpar(document.getElementById(id).value);
                    }
                });
                const saldoRest = Math.max(0, Math.round((liquido - somaOutros) * 100) / 100);
                targetEl.value = fmt(saldoRest);
                targetEl.style.borderColor = '#0284c7';
                targetEl.style.boxShadow   = '0 0 0 2px rgba(2,132,199,0.25)';
                setTimeout(() => { targetEl.style.borderColor = ''; targetEl.style.boxShadow = ''; }, 1200);
                calc();
            });
        });

        const modal = document.getElementById('sunday-modal-ret');
        const form  = document.getElementById('form-retificar');
        document.getElementById('btn-ret-voltar').addEventListener('click', () => { modal.style.display = 'none'; });
        let retFoco = null;
        const retAvisoModal = document.getElementById('sunday-modal-ret-aviso');
        const abrirRetAviso = (titulo, msg, campo) => {
            document.getElementById('ret-aviso-titulo').innerText = titulo;
            document.getElementById('ret-aviso-msg').innerHTML    = msg;
            retFoco = campo;
            retAvisoModal.style.display = 'flex';
        };
        const fecharRetAviso = () => {
            retAvisoModal.style.display = 'none';
            if (retFoco) {
                retFoco.focus();
                retFoco.style.borderColor = '#d97706';
                retFoco.style.boxShadow   = '0 0 0 2px rgba(217,119,6,0.25)';
            }
        };
        document.getElementById('ret-aviso-ok').onclick    = fecharRetAviso;
        document.getElementById('ret-aviso-close').onclick = fecharRetAviso;

        document.getElementById('btn-abrir-modal-ret').addEventListener('click', () => {
            const elMotivo = document.getElementById('motivo_retificacao');
            const motivo   = elMotivo.value.trim();
            if (!motivo) {
                abrirRetAviso('✏️ Motivo da Retificação Obrigatório', 'Por segurança e auditoria, preencha o campo <strong>Justificativa / Motivo da Alteração</strong> explicando o que foi corrigido.', elMotivo);
                return;
            }
            let partes = [];
            [['ret_dinheiro','Dinheiro'],['ret_credito','Crédito'],['ret_debito','Débito'],['ret_pix','Pix'],['ret_boleto','Boleto'],['ret_deposito_bradesco','Depósito (Bradesco)'],['ret_deposito_itau','Depósito (Itaú)'],['ret_cheque','Cheque'],['ret_troca','🔄 Troca de Mercadoria']].forEach(([id, lbl]) => {
                const v = limpar(document.getElementById(id).value);
                if (v > 0) partes.push(lbl + ': ' + fmt(v));
            });
            if (partes.length === 0 && !ehVisaoGlobal) {
                abrirRetAviso('💳 Informe a Forma de Pagamento', 'Preencha pelo menos uma <strong>Forma de Pagamento</strong> com valor maior que R$ 0,00.', document.getElementById('ret_dinheiro'));
                return;
            }
            const vTrocaVal = limpar(document.getElementById('ret_troca').value);
            const elMotTroca = document.getElementById('ret_motivo_troca');
            if (vTrocaVal > 0.005 && elMotTroca && !elMotTroca.value.trim()) {
                abrirRetAviso('🔄 Motivo da Troca Obrigatório', 'Ao informar um valor em <strong>🔄 Troca de Mercadoria</strong>, descreva qual peça foi trocada ou o pedido de origem.', elMotTroca);
                return;
            }

            const descN = limpar(document.getElementById('ret_desconto').value);
            if (descN > valorSemDesconto + 0.01) {
                abrirRetAviso('🏷️ Desconto Acima do Valor do Pedido', 'O desconto informado (<strong>' + fmt(descN) + '</strong>) não pode ser maior que o valor bruto do pedido (<strong>' + fmt(valorSemDesconto) + '</strong>).', document.getElementById('ret_desconto'));
                return;
            }
            if (statusOriginal === 'completed' && !ehVisaoGlobal && descN > descontoOriginal + 0.01) {
                abrirRetAviso(
                    '🔒 Desconto Bloqueado em Pedido Concluído',
                    'Este pedido já está <strong>Concluído (100% quitado)</strong>. Usuários do perfil Loja não podem aumentar o desconto após a quitação (desconto atual: <strong>' + fmt(descontoOriginal) + '</strong>).<br><br>Para conceder desconto adicional em venda já concluída, solicite à Gerência/Admin.',
                    document.getElementById('ret_desconto')
                );
                return;
            }
            const liquidoNovo = Math.max(0, valorSemDesconto - descN);
            const somaPaga    = ['ret_dinheiro','ret_credito','ret_debito','ret_pix','ret_boleto','ret_deposito_bradesco','ret_deposito_itau','ret_cheque','ret_troca']
                .reduce((a, id) => a + limpar(document.getElementById(id).value), 0);
            if (somaPaga > liquidoNovo + 0.01) {
                abrirRetAviso(
                    '⚠️ Valor Informado Acima do Pedido',
                    'A soma das formas de pagamento informadas (<strong>' + fmt(somaPaga) + '</strong>) ultrapassa o valor líquido do pedido (<strong>' + fmt(liquidoNovo) + '</strong>) em <strong>' + fmt(somaPaga - liquidoNovo) + '</strong>.<br><br>Verifique se você esqueceu de zerar a forma de pagamento anterior (você pode clicar em <strong>🔄 Zerar Formas de Pagamento</strong>).',
                    null
                );
                return;
            }
            if (statusOriginal === 'completed' && !ehVisaoGlobal && somaPaga < liquidoNovo - 0.01) {
                abrirRetAviso(
                    '🔒 Pedido já Concluído (100% Quitado)',
                    'Este pedido já está <strong>Concluído e Finalizado</strong>. Como operador de Loja, você pode alterar as formas de pagamento (ex: de Cartão para Pix), mas o valor total informado deve quitar o pedido (<strong>' + fmt(liquidoNovo) + '</strong>).<br><br>Faltam <strong>' + fmt(liquidoNovo - somaPaga) + '</strong> para quitar. Para reabrir, estornar ou cancelar vendas concluídas, solicite autorização da Gerência.',
                    document.getElementById('ret_dinheiro')
                );
                return;
            }

            document.getElementById('modal-ret-depois').innerText = (partes.length > 0 ? partes.join(' | ') : 'Sem pagamento (R$ 0,00 — pedido voltará para "Pedido pronto")') + (descN > 0 ? ' (Desconto: -' + fmt(descN) + ')' : ' (Sem desconto)');
            document.getElementById('modal-ret-motivo').innerText = motivo;
            modal.style.display = 'flex';
        });
        document.getElementById('btn-ret-confirmar').addEventListener('click', function() {
            this.disabled = true;
            this.innerText = 'Salvando...';
            form.submit();
        });

        // Fechamento de Modais com ESC e Clique no Backdrop na Retificação (P3-2)
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape' || e.keyCode === 27) {
                const modais = document.querySelectorAll('#sunday-modal-ret, #sunday-modal-ret-aviso');
                modais.forEach(m => {
                    if (m && m.style.display !== 'none') {
                        m.style.display = 'none';
                    }
                });
            }
        });

        document.querySelectorAll('#sunday-modal-ret, #sunday-modal-ret-aviso').forEach(m => {
            m.addEventListener('click', function(e) {
                if (e.target === m) {
                    m.style.display = 'none';
                }
            });
        });
    });
    </script>
    <?php
}
