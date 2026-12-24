<?php
namespace GeorgKlosterPrihodSocial;

defined( 'ABSPATH' ) || exit;

/** Official publishing transports. */
final class Social_Providers {
    public const VK_API_VERSION = '5.199';
    public const META_GRAPH_API_VERSION = 'v27.0';
    public static function supports( string $id ): bool { return in_array( $id, array( 'instagram', 'vk', 'ok' ), true ); }

    public static function vk_community_target( string $value ): string {
        if ( ! preg_match( '/^-?(?:club)?([1-9][0-9]*)$/iD', trim( $value ), $match ) ) { return $value; }
        return '-' . $match[1];
    }

    public static function valid( string $id, array $settings ): bool {
        foreach ( array( 'token', 'target', 'api_version', 'application_key', 'application_secret' ) as $field ) { if ( isset( $settings[$field] ) && ! is_string( $settings[$field] ) ) { return false; } }
        if ( empty( $settings['enabled'] ) || ! is_string( $settings['token'] ) || ! preg_match( '/^[A-Za-z0-9._~-]+$/D', $settings['token'] ) ) { return false; }
        if ( 'vk' === $id ) { return (bool) preg_match( '/^-[1-9][0-9]*$/D', self::vk_community_target( $settings['target'] ) ) && (bool) preg_match( '/^[0-9]+\.[0-9]+$/D', $settings['api_version'] ); }
        if ( ! preg_match( '/^[1-9][0-9]*$/D', $settings['target'] ) ) { return false; }
        if ( 'instagram' === $id ) { return (bool) preg_match( '/^v[0-9]+\.[0-9]+$/D', $settings['api_version'] ); }
        return 'ok' === $id && (bool) preg_match( '/^[A-Za-z0-9]+$/D', $settings['application_key'] ?? '' ) && (bool) preg_match( '/^[A-Za-z0-9._-]+$/D', $settings['application_secret'] ?? '' );
    }

    public static function image( int $post_id ): string {
        return self::attachment_image( (int) get_post_thumbnail_id( $post_id ) );
    }

    public static function attachment_image( int $id ): string {
        $url = $id && 'image/jpeg' === get_post_mime_type( $id ) ? wp_get_attachment_url( $id ) : '';
        return is_string( $url ) && wp_http_validate_url( $url ) && 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ? $url : '';
    }

    public static function help( string $id ): string {
        if ( 'instagram' === $id ) { return __( 'Use a professional Instagram account linked to a Facebook Page and a token with instagram_basic and instagram_content_publish permissions. A public HTTPS JPEG featured image is required. The container is processed in the background before publication.', 'georg-kloster-connect-hub' ); }
        if ( 'vk' === $id ) { return ''; }
        return __( 'Use an OK application with GROUP_CONTENT permission, an access token, application public key and application secret. Only publication to the configured group is enabled.', 'georg-kloster-connect-hub' );
    }

    private static function call( string $method, string $url, array $body, array $headers = array() ): array {
        $args = array( 'method' => $method, 'timeout' => 15, 'redirection' => 0, 'headers' => $headers );
        if ( 'GET' !== $method ) { $args['body'] = $body; }
        try { $response = wp_safe_remote_request( $url, $args ); }
        catch ( \Throwable $error ) { $response = new \WP_Error( 'transport', 'Transport failed.' ); }
        $code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
        $data = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
        return array( $code, $data );
    }

    private static function api_error_details( $data ): array {
        if ( ! is_array( $data ) ) { return array(); }
        $error = isset( $data['error'] ) && is_array( $data['error'] ) ? $data['error'] : $data;
        $details = array();
        foreach ( array( 'message', 'type', 'code', 'error_subcode', 'fbtrace_id', 'error_user_title', 'error_user_msg', 'error_msg', 'error_code', 'is_transient' ) as $key ) {
            if ( ! isset( $error[ $key ] ) || ! is_scalar( $error[ $key ] ) ) { continue; }
            $value = is_bool( $error[ $key ] ) ? ( $error[ $key ] ? 'true' : 'false' ) : sanitize_text_field( (string) $error[ $key ] );
            if ( '' !== $value ) { $details[ $key ] = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 500 ) : substr( $value, 0, 500 ); }
        }
        return $details;
    }

    private static function result( int $code, bool $accepted, bool $pending = false, array $response = array(), bool $retry = false, $api_response = array() ): array {
        return array( 'http_code' => $code, 'accepted' => $accepted, 'pending' => $pending, 'response' => $response, 'api_error' => self::api_error_details( $api_response ), 'retry' => $retry || 0 === $code || 429 === $code || $code >= 500, 'error' => $accepted || $pending ? '' : __( 'The remote API did not confirm publication. Check permissions, credentials and account limits.', 'georg-kloster-connect-hub' ) );
    }

    /** Experiment: use VK's message-photo upload with a community token. */
    private static function vk_message_photo( array $settings, array $job ): string {
        if ( 'post' !== ( $job['kind'] ?? '' ) || empty( $job['source'] ) ) { return ''; }
        $image_id = (int) get_post_thumbnail_id( (int) $job['source'] );
        $mime = $image_id ? get_post_mime_type( $image_id ) : '';
        if ( ! in_array( $mime, array( 'image/jpeg', 'image/png' ), true ) ) { return ''; }
        $file = get_attached_file( $image_id );
        if ( ! is_string( $file ) || ! is_file( $file ) ) { return ''; }
        $size = filesize( $file );
        if ( ! $size || $size > 10 * 1024 * 1024 ) { return ''; }
        $contents = @file_get_contents( $file ); // A missing or unreadable image must not block publication.
        if ( ! is_string( $contents ) || strlen( $contents ) !== $size ) { return ''; }
        $api = 'https://api.vk.com/method/';
        $auth = array( 'access_token' => $settings['token'], 'v' => $settings['api_version'] );
        list( $code, $server ) = self::call( 'POST', $api . 'photos.getMessagesUploadServer', $auth + array( 'group_id' => ltrim( self::vk_community_target( $settings['target'] ), '-' ) ) );
        $upload_url = $server['response']['upload_url'] ?? '';
        $host = is_string( $upload_url ) ? wp_parse_url( $upload_url, PHP_URL_HOST ) : '';
        if ( 200 !== $code || ! is_string( $host ) || 'https' !== wp_parse_url( $upload_url, PHP_URL_SCHEME ) || ! preg_match( '/^(?:[a-z0-9-]+\.)*(?:vk\.com|vk\.ru|userapi\.com)$/iD', $host ) ) { return ''; }
        $boundary = 'gkch' . wp_generate_password( 24, false, false );
        $field = str_contains( (string) wp_parse_url( $upload_url, PHP_URL_PATH ), '/v2/bulk_upload' ) ? 'file1' : 'photo';
        $body = '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $field . "\"; filename=\"image." . ( 'image/png' === $mime ? 'png' : 'jpg' ) . "\"\r\nContent-Type: " . $mime . "\r\n\r\n" . $contents . "\r\n--" . $boundary . "--\r\n";
        try { $response = wp_safe_remote_request( $upload_url, array( 'method' => 'POST', 'timeout' => 30, 'redirection' => 0, 'headers' => array( 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ), 'body' => $body, 'limit_response_size' => 65536 ) ); }
        catch ( \Throwable $error ) { return ''; }
        if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) { return ''; }
        $uploaded = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $uploaded ) || ! isset( $uploaded['server'], $uploaded['photo'], $uploaded['hash'] ) || ! is_scalar( $uploaded['server'] ) || ! is_string( $uploaded['photo'] ) || ! is_string( $uploaded['hash'] ) ) { return ''; }
        list( $code, $saved ) = self::call( 'POST', $api . 'photos.saveMessagesPhoto', $auth + array( 'server' => (string) $uploaded['server'], 'photo' => $uploaded['photo'], 'hash' => $uploaded['hash'] ) );
        $photo = $saved['response'][0] ?? null;
        if ( 200 !== $code || ! is_array( $photo ) || ! preg_match( '/^-?[1-9][0-9]*$/D', (string) ( $photo['owner_id'] ?? '' ) ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) ( $photo['id'] ?? '' ) ) ) { return ''; }
        $attachment = 'photo' . $photo['owner_id'] . '_' . $photo['id'];
        if ( isset( $photo['access_key'] ) && is_string( $photo['access_key'] ) && preg_match( '/^[A-Za-z0-9_-]+$/D', $photo['access_key'] ) ) { $attachment .= '_' . $photo['access_key']; }
        return $attachment;
    }

    /** Prepare a readable VK excerpt while retaining paragraph boundaries. */
    private static function vk_post_text( int $post_id, string $fallback ): string {
        $post = get_post( $post_id );
        if ( ! $post || ! isset( $post->post_content, $post->post_title ) ) { return $fallback; }
        $title = trim( html_entity_decode( wp_strip_all_tags( (string) $post->post_title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        $html = strip_shortcodes( (string) $post->post_content );
        $html = preg_replace( '/<br\s*\/?\s*>/i', "\n", $html );
        $html = preg_replace( '/<\s*li(?:\s[^>]*)?>/i', "\n• ", $html );
        $html = preg_replace( '/<\s*\/(?:p|div|h[1-6]|blockquote|ul|ol|li)\s*>/i', "\n\n", $html );
        $text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $text = preg_replace( '/[\t ]*\r?\n[\t ]*/u', "\n", $text );
        $text = trim( preg_replace( '/\n{3,}/', "\n\n", $text ) );
        if ( '' !== $title ) { $text = preg_replace( '/^' . preg_quote( $title, '/' ) . '(?:\s*\n+|\s*$)/u', '', $text, 1 ); }
        if ( preg_match( '/^(.{700}).+/us', $text, $match ) ) { $text = rtrim( $match[1] ) . '…'; }
        return trim( $title . ( '' !== $text && '' !== $title ? "\n\n" : '' ) . $text );
    }

    public static function send( string $id, array $settings, array &$job ): array {
        if ( 'instagram' === $id ) { return self::instagram( $settings, $job ); }
        $text = $job['text'] . "\n" . $job['url'];
        if ( 'vk' === $id ) {
            $target = self::vk_community_target( $settings['target'] );
            $message = $job['text'];
            if ( 'post' === ( $job['kind'] ?? '' ) && ! empty( $job['source'] ) ) {
                $message = self::vk_post_text( (int) $job['source'], $message );
                $title = trim( wp_strip_all_tags( get_the_title( (int) $job['source'] ) ) );
                $prefix = $title . "\n";
                if ( '' !== $title && str_starts_with( $message, $prefix ) ) {
                    $excerpt = ltrim( substr( $message, strlen( $prefix ) ) );
                    if ( str_starts_with( $excerpt, $title ) ) { $excerpt = ltrim( substr( $excerpt, strlen( $title ) ) ); }
                    $message = $title . ( '' !== $excerpt ? "\n\n" . $excerpt : '' );
                }
            }
            if ( '' !== $job['url'] ) { $message .= "\n\n" . __( 'Read the news', 'georg-kloster-connect-hub' ) . ': ' . $job['url']; }
            $body = array( 'access_token' => $settings['token'], 'v' => $settings['api_version'], 'owner_id' => $target, 'from_group' => 1, 'message' => $message, 'guid' => substr( hash( 'sha256', $target . $job['source'] . $text . ( $job['reply_context']['configuration'] ?? '' ) ), 0, 32 ) );
            $photo = self::vk_message_photo( $settings, $job );
            if ( '' !== $photo ) { $body['attachments'] = $photo; }
            list( $code, $data ) = self::call( 'POST', 'https://api.vk.com/method/wall.post', $body );
            // Retry only an explicit attachment rejection; timeouts may already have published the post.
            if ( '' !== $photo && 200 === $code && is_array( $data ) && in_array( $data['error']['error_code'] ?? null, array( 15, 100 ), true ) ) {
                unset( $body['attachments'] );
                list( $code, $data ) = self::call( 'POST', 'https://api.vk.com/method/wall.post', $body );
            }
            $remote_id = is_array( $data ) ? ( $data['response']['post_id'] ?? null ) : null;
            $accepted = 200 === $code && is_array( $data ) && ! isset( $data['error'] ) && is_scalar( $remote_id ) && preg_match( '/^[1-9][0-9]*$/D', (string) $remote_id );
            $retry = is_array( $data ) && in_array( $data['error']['error_code'] ?? null, array( 6, 10, 29 ), true );
            return self::result( $code, $accepted, false, $accepted ? array( 'id' => (string) $data['response']['post_id'] ) : array(), $retry, $accepted ? array() : $data );
        }
        if ( 'ok' !== $id ) { return self::result( 0, false ); }
        $media = array( array( 'type' => 'text', 'text' => $job['text'] ) );
        if ( '' !== $job['url'] ) { $media[] = array( 'type' => 'link', 'url' => $job['url'] ); }
        $body = array( 'method' => 'mediatopic.post', 'application_key' => $settings['application_key'], 'format' => 'json', 'type' => 'GROUP_THEME', 'gid' => $settings['target'], 'attachment' => wp_json_encode( array( 'media' => $media, 'onBehalfOfGroup' => 'true' ) ) );
        ksort( $body, SORT_STRING ); $signature = '';
        foreach ( $body as $key => $value ) { $signature .= $key . '=' . $value; }
        $body['sig'] = md5( $signature . md5( $settings['token'] . $settings['application_secret'] ) );
        $body['access_token'] = $settings['token'];
        list( $code, $data ) = self::call( 'POST', 'https://api.ok.ru/fb.do', $body );
        $accepted = 200 === $code && ( is_string( $data ) || is_int( $data ) ) && preg_match( '/^[1-9][0-9]*$/D', (string) $data );
        $result = self::result( $code, (bool) $accepted, false, $accepted ? array( 'id' => (string) $data ) : array(), false, $accepted ? array() : $data );
        // OK has no publication idempotency key. A timeout needs a human check.
        if ( 0 === $code || $code >= 500 ) { $result['uncertain'] = true; $result['retry'] = false; }
        return $result;
    }

    private static function instagram( array $settings, array &$job ): array {
        $base = 'https://graph.facebook.com/' . $settings['api_version'] . '/';
        $headers = array( 'Authorization' => 'Bearer ' . $settings['token'] );
        if ( empty( $job['container_id'] ) ) {
            $image = $job['image_url'] ?? '';
            if ( ! $image ) { $result = self::result( 400, false ); $result['error'] = __( 'Instagram requires a public JPEG featured image.', 'georg-kloster-connect-hub' ); return $result; }
            list( $code, $data ) = self::call( 'POST', $base . $settings['target'] . '/media', array( 'image_url' => $image, 'caption' => wp_html_excerpt( $job['text'] . "\n" . $job['url'], 2200, '…' ) ), $headers );
            if ( $code >= 200 && $code < 300 && is_array( $data ) && isset( $data['id'] ) && is_scalar( $data['id'] ) && preg_match( '/^[0-9]+$/D', (string) $data['id'] ) ) {
                $job['container_id'] = (string) $data['id'];
                return self::result( $code, false, true );
            }
            return self::result( $code, false, false, array(), ! empty( $data['error']['is_transient'] ), $data );
        }
        if ( ! preg_match( '/^[0-9]+$/D', (string) $job['container_id'] ) ) { return self::result( 400, false ); }
        list( $code, $data ) = self::call( 'GET', add_query_arg( 'fields', 'status_code', $base . $job['container_id'] ), array(), $headers );
        $status = is_array( $data ) ? ( $data['status_code'] ?? '' ) : '';
        if ( 200 !== $code || ! is_string( $status ) || '' === $status ) { return self::result( $code, false, false, array(), false, $data ); }
        if ( 'PUBLISHED' === $status ) { return self::result( $code, true, false, array( 'container_id' => $job['container_id'] ) ); }
        if ( 'IN_PROGRESS' === $status ) { return self::result( $code, false, true ); }
        if ( 'FINISHED' !== $status ) { $job['container_terminal'] = true; return self::result( 400, false, false, array(), false, $data ); }
        list( $code, $data ) = self::call( 'POST', $base . $settings['target'] . '/media_publish', array( 'creation_id' => $job['container_id'] ), $headers );
        $accepted = $code >= 200 && $code < 300 && is_array( $data ) && ! empty( $data['id'] ) && is_scalar( $data['id'] );
        // Reuse this same container after transient failures; never create another post.
        return self::result( $code, $accepted, false, $accepted ? array( 'id' => (string) $data['id'] ) : array(), ! empty( $data['error']['is_transient'] ), $accepted ? array() : $data );
    }
}
