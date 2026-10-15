<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
/**
 * Variables set by OAuth\Server before including:
 * $client, $scope, $error (optional), $state, $code_challenge, $code_challenge_method, $redirect_uri,
 * $redirect_host (domain access is sent to), $brand_warning (product name the client impersonates, or '')
 */
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo( 'charset' ); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php esc_html_e( 'Authorize Access', 'bcs-mcp-manager' ); ?> &mdash; <?php bloginfo( 'name' ); ?></title>
    <?php wp_head(); ?>
</head>
<body class="bcsmcp-oauth-authorize">

<div class="bcsmcp-auth-wrap">
    <div class="bcsmcp-auth-card">

        <div class="bcsmcp-auth-logo">
            <span class="bcsmcp-auth-logo-text"><?php esc_html_e( 'MCP Connector', 'bcs-mcp-manager' ); ?></span>
        </div>

        <?php if ( ! empty( $error ) ) : ?>
            <div class="bcsmcp-auth-error">
                <?php echo esc_html( $error ); ?>
            </div>
        <?php endif; ?>

        <h1 class="bcsmcp-auth-title"><?php esc_html_e( 'Connect this AI client?', 'bcs-mcp-manager' ); ?></h1>
        <p class="bcsmcp-auth-sub">
            <?php
            // phpcs:disable WordPress.WP.I18n.MissingTranslatorsComment
            printf(
                /* translators: %s: Name of the OAuth client/application requesting access. */
                esc_html__( '%s is requesting access to your WordPress site.', 'bcs-mcp-manager' ),
                '<span class="bcsmcp-auth-client-name">' . esc_html( $client['client_name'] ?? 'Unknown Client' ) . '</span>'
            );
            // phpcs:enable WordPress.WP.I18n.MissingTranslatorsComment
            ?>
        </p>

        <?php if ( ! empty( $brand_warning ) ) : ?>
            <div class="bcsmcp-auth-error" role="alert">
                <?php
                printf(
                    /* translators: 1: AI product name such as Claude, 2: domain name the access would be sent to. */
                    esc_html__( 'Warning: this client calls itself %1$s, but it would send access to %2$s, which is not a %1$s address. Do not approve it unless you set up this client yourself.', 'bcs-mcp-manager' ),
                    esc_html( $brand_warning ),
                    '<strong>' . esc_html( $redirect_host ?? '' ) . '</strong>'
                );
                ?>
            </div>
        <?php endif; ?>

        <p class="bcsmcp-auth-sub">
            <?php
            printf(
                /* translators: %s: domain name the authorization is sent to after approval. */
                esc_html__( 'After you approve, access is sent to: %s', 'bcs-mcp-manager' ),
                '<strong class="bcsmcp-auth-client-name">' . esc_html( $redirect_host ?? '' ) . '</strong>'
            );
            ?>
        </p>

        <?php
        $current_user = wp_get_current_user();
        $avatar       = get_avatar_url( $current_user->ID, [ 'size' => 36 ] );
        ?>
        <div class="bcsmcp-auth-user">
            <img src="<?php echo esc_url( $avatar ); ?>" alt="<?php echo esc_attr( $current_user->display_name ); ?>">
            <div>
                <div class="name"><?php echo esc_html( $current_user->display_name ); ?></div>
                <div class="email"><?php echo esc_html( $current_user->user_email ); ?></div>
            </div>
        </div>

        <div class="bcsmcp-auth-scopes">
            <h3><?php esc_html_e( 'This will allow', 'bcs-mcp-manager' ); ?></h3>
            <ul>
                <li>
                    <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                    <?php esc_html_e( 'Read and write posts, pages, and media', 'bcs-mcp-manager' ); ?>
                </li>
                <li>
                    <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                    <?php esc_html_e( 'Manage categories, tags, and menus', 'bcs-mcp-manager' ); ?>
                </li>
                <li>
                    <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                <?php esc_html_e( 'Use tools allowed by your WordPress account', 'bcs-mcp-manager' ); ?>
                </li>
            </ul>
        </div>

        <p class="bcsmcp-auth-note"><?php esc_html_e( 'Site content and data returned by the tools this client calls will be sent to the AI service behind it and handled under that provider\'s terms and privacy policy.', 'bcs-mcp-manager' ); ?></p>
        <p class="bcsmcp-auth-note"><?php esc_html_e( 'Only approve a client you trust. You can disconnect it later from Connection health.', 'bcs-mcp-manager' ); ?></p>

        <form method="POST" action="<?php echo esc_url( home_url( '/authorize' ) ); ?>">
            <?php wp_nonce_field( 'bcs_mcp_authorize' ); ?>
            <input type="hidden" name="client_id"             value="<?php echo esc_attr( $client['client_id'] ?? '' ); ?>">
            <input type="hidden" name="redirect_uri"          value="<?php echo esc_attr( $redirect_uri ?? '' ); ?>">
            <input type="hidden" name="state"                 value="<?php echo esc_attr( $state ?? '' ); ?>">
            <input type="hidden" name="code_challenge"        value="<?php echo esc_attr( $code_challenge ?? '' ); ?>">
            <input type="hidden" name="code_challenge_method" value="<?php echo esc_attr( $code_challenge_method ?? 'S256' ); ?>">
            <input type="hidden" name="scope"                 value="<?php echo esc_attr( $scope ?? '' ); ?>">

            <div class="bcsmcp-auth-actions">
                <button type="submit" name="action" value="deny"  class="bcsmcp-btn bcsmcp-btn-secondary">
                    <?php esc_html_e( 'Cancel', 'bcs-mcp-manager' ); ?>
                </button>
                <button type="submit" name="action" value="allow" class="bcsmcp-btn bcsmcp-btn-primary">
                    <?php esc_html_e( 'Allow connection', 'bcs-mcp-manager' ); ?>
                </button>
            </div>
        </form>

    </div>
</div>

<?php wp_footer(); ?>
</body>
</html>
