<?php
namespace GeorgKlosterPrihodSocial;

defined( 'ABSPATH' ) || exit;

/** WordPress subscriber list, with bounded database queries. */
final class Telegram_Subscriber_Table extends \WP_List_Table {
    private array $languages;

    public function __construct( array $languages ) {
        parent::__construct( array( 'singular' => 'subscriber', 'plural' => 'subscribers', 'ajax' => false ) );
        $this->languages = $languages;
    }

    public function get_columns(): array {
        return array( 'subscriber' => __( 'Subscriber', 'georg-kloster-connect-hub' ), 'language' => __( 'Language', 'georg-kloster-connect-hub' ), 'created_at' => __( 'Subscribed', 'georg-kloster-connect-hub' ), 'last_seen' => __( 'Last interaction', 'georg-kloster-connect-hub' ) );
    }

    protected function get_sortable_columns(): array {
        return array( 'subscriber' => array( 'name', false ), 'language' => array( 'language', false ), 'created_at' => array( 'created_at', true ), 'last_seen' => array( 'last_seen', false ) );
    }

    public function prepare_items(): void {
        global $wpdb;
        $table = Telegram_Bot::tables()['subscribers'];
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filters.
        $search = isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
        $language = isset( $_GET['subscriber_language'] ) && is_string( $_GET['subscriber_language'] ) ? sanitize_key( wp_unslash( $_GET['subscriber_language'] ) ) : '';
        $sort = isset( $_GET['orderby'] ) && is_string( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'created_at';
        $order_input = isset( $_GET['order'] ) && is_string( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : '';
        $order = 'asc' === $order_input ? 'asc' : 'desc';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $columns = array( 'name' => 'first_name', 'language' => 'language', 'created_at' => 'created_at', 'last_seen' => 'last_seen' );
        $orderby = $columns[ $sort ] ?? 'created_at';
        $like = '%' . $wpdb->esc_like( $search ) . '%';
        if ( ! isset( $this->languages[ $language ] ) ) { $language = ''; }
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned subscriber table; paginated live admin view.
        $total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status='active' AND (%s='' OR first_name LIKE %s OR last_name LIKE %s OR CONCAT_WS(' ',first_name,last_name) LIKE %s OR username LIKE %s OR chat_id LIKE %s) AND (%s='' OR language=%s)", $table, $search, $like, $like, $like, $like, $like, $language, $language ) );
        $per_page = 20; $page = max( 1, min( $this->get_pagenum(), max( 1, (int) ceil( $total / $per_page ) ) ) );
        $this->items = $wpdb->get_results( $wpdb->prepare( "SELECT id,chat_id,language,created_at,first_name,last_name,username,photo_file_id,last_seen FROM %i WHERE status='active' AND (%s='' OR first_name LIKE %s OR last_name LIKE %s OR CONCAT_WS(' ',first_name,last_name) LIKE %s OR username LIKE %s OR chat_id LIKE %s) AND (%s='' OR language=%s) ORDER BY CASE WHEN %s='asc' THEN %i END ASC, CASE WHEN %s='desc' THEN %i END DESC, id DESC LIMIT %d OFFSET %d", $table, $search, $like, $like, $like, $like, $like, $language, $language, $order, $orderby, $order, $orderby, $per_page, ( $page - 1 ) * $per_page ), ARRAY_A );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'subscriber' );
        $this->set_pagination_args( array( 'total_items' => $total, 'per_page' => $per_page ) );
    }

    protected function extra_tablenav( $which ): void {
        if ( 'top' !== $which ) { return; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
        $selected = isset( $_GET['subscriber_language'] ) && is_string( $_GET['subscriber_language'] ) ? sanitize_key( wp_unslash( $_GET['subscriber_language'] ) ) : '';
        echo '<div class="alignleft actions"><label class="screen-reader-text" for="gkch-subscriber-language">' . esc_html__( 'Language', 'georg-kloster-connect-hub' ) . '</label><select id="gkch-subscriber-language" name="subscriber_language"><option value="">' . esc_html__( 'All languages', 'georg-kloster-connect-hub' ) . '</option>';
        foreach ( $this->languages as $code => $data ) { echo '<option value="' . esc_attr( $code ) . '"' . selected( $selected, $code, false ) . '>' . esc_html( $data['name'] ?? $code ) . '</option>'; }
        echo '</select> '; submit_button( __( 'Filter', 'georg-kloster-connect-hub' ), '', 'filter_action', false ); echo '</div>';
    }

    public function column_subscriber( $item ): string {
        $id = (int) $item['id'];
        $name = trim( ( $item['first_name'] ?? '' ) . ' ' . ( $item['last_name'] ?? '' ) );
        $name = $name ?: (string) $item['chat_id'];
        $avatar = '';
        if ( ! empty( $item['photo_file_id'] ) ) {
            $url = wp_nonce_url( add_query_arg( array( 'action' => 'gkch_telegram_avatar', 'subscriber' => $id ), admin_url( 'admin-post.php' ) ), 'gkch_avatar_' . $id );
            $avatar = '<img width="32" height="32" alt="" style="float:left;margin:0 8px 4px 0;object-fit:cover" src="' . esc_url( $url ) . '">';
        }
        $label = $avatar . '<strong>' . esc_html( $name ) . '</strong><br><span>' . esc_html( $item['chat_id'] ) . '</span>';
        if ( ! empty( $item['username'] ) ) { $label .= ' · <a href="' . esc_url( 'https://t.me/' . $item['username'] ) . '">@' . esc_html( $item['username'] ) . '</a>'; }
        $actions = array(
            'message' => '<button type="button" class="button-link gkch-personal-open" data-id="' . esc_attr( $id ) . '" data-name="' . esc_attr( $name ) . '">' . esc_html__( 'Send message', 'georg-kloster-connect-hub' ) . '</button>',
            'refresh' => '<button type="submit" class="button-link" form="gkch-refresh-' . esc_attr( $id ) . '">' . esc_html__( 'Refresh profile', 'georg-kloster-connect-hub' ) . '</button>',
            'remove' => '<button type="submit" class="button-link-delete" form="gkch-remove-' . esc_attr( $id ) . '" onclick="return confirm(' . esc_attr( wp_json_encode( __( 'Remove this subscriber?', 'georg-kloster-connect-hub' ) ) ) . ')">' . esc_html__( 'Remove', 'georg-kloster-connect-hub' ) . '</button>',
        );
        return $label . $this->row_actions( $actions );
    }

    public function column_default( $item, $column_name ): string {
        if ( 'language' === $column_name ) { return esc_html( $this->languages[ $item['language'] ]['name'] ?? $item['language'] ); }
        return esc_html( $item[ $column_name ] ?? '' );
    }

    public function no_items(): void { esc_html_e( 'There are no active subscribers.', 'georg-kloster-connect-hub' ); }

    public function render_action_forms(): void {
        foreach ( (array) $this->items as $row ) {
            foreach ( array( 'refresh' => 'refresh_subscriber', 'remove' => 'remove_subscriber' ) as $key => $action ) {
                $id = (int) $row['id'];
                echo '<form id="gkch-' . esc_attr( $key ) . '-' . esc_attr( $id ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="gkch_telegram_action"><input type="hidden" name="item_action" value="' . esc_attr( $action ) . '"><input type="hidden" name="item_id" value="' . esc_attr( $id ) . '">';
                wp_nonce_field( 'gkch_telegram_action_' . $action . '_' . $id ); echo '</form>';
            }
        }
    }
}
