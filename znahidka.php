<?php
/**
 * Plugin Name: Znahidka.org - Lost & Found
 * Update URI: https://github.com/portallcomua/znahidka
 * Description: Система для загублених речей з унікальними кодами наліпок
 * Version: 1.0
 * Author: Znahidka.org
 */

// Захист від прямого доступу
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// ========================
// 1. АКТИВАЦІЯ ПЛАГІНА - створення таблиць і опцій
// ========================
register_activation_hook( __FILE__, 'znahidka_activate' );
function znahidka_activate() {
    // Таблиця для збереження дозволених кодів наліпок
    global $wpdb;
    $table_codes = $wpdb->prefix . 'znahidka_codes';
    $charset_collate = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE IF NOT EXISTS $table_codes (
        id mediumint(9) NOT NULL AUTO_INCREMENT,
        code varchar(50) NOT NULL UNIQUE,
        is_used tinyint(1) DEFAULT 0,
        user_id bigint(20) DEFAULT NULL,
        PRIMARY KEY (id)
    ) $charset_collate;";

    require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
    dbDelta( $sql );

    // Таблиця для особистих повідомлень
    $table_messages = $wpdb->prefix . 'znahidka_messages';
    $sql_messages = "CREATE TABLE IF NOT EXISTS $table_messages (
        id mediumint(9) NOT NULL AUTO_INCREMENT,
        item_code varchar(50) NOT NULL,
        sender_name varchar(100),
        sender_contact varchar(200),
        message text NOT NULL,
        created_at datetime DEFAULT CURRENT_TIMESTAMP,
        is_read tinyint(1) DEFAULT 0,
        PRIMARY KEY (id)
    ) $charset_collate;";
    dbDelta( $sql_messages );

    // Додаємо демо-коди (для тестування)
    $demo_codes = array( '0001', '0002', '0003' );
    foreach ( $demo_codes as $code ) {
        if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table_codes WHERE code = %s", $code ) ) ) {
            $wpdb->insert( $table_codes, array( 'code' => $code, 'is_used' => 0 ) );
        }
    }
}

// ========================
// 2. РЕЄСТРАЦІЯ ТІЛЬКИ ПО КОДАХ
// ========================
add_filter( 'registration_errors', 'znahidka_registration_errors', 10, 3 );
function znahidka_registration_errors( $errors, $sanitized_user_login, $user_email ) {
    $code = sanitize_text_field( $_POST['user_login'] );
    global $wpdb;
    $table_codes = $wpdb->prefix . 'znahidka_codes';
    $exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table_codes WHERE code = %s AND is_used = 0", $code ) );

    if ( ! $exists ) {
        $errors->add( 'invalid_code', '<strong>Помилка</strong>: Наклейки з таким кодом не існує або вона вже використана.' );
    }

    // Також перевіряємо, чи не зайнятий email
    if ( email_exists( $user_email ) ) {
        $errors->add( 'email_exists', '<strong>Помилка</strong>: Цей email вже зареєстрований.' );
    }

    return $errors;
}

add_action( 'user_register', 'znahidka_user_register', 10, 1 );
function znahidka_user_register( $user_id ) {
    $code = sanitize_text_field( $_POST['user_login'] );
    global $wpdb;
    $table_codes = $wpdb->prefix . 'znahidka_codes';

    // Позначаємо код як використаний
    $wpdb->update(
        $table_codes,
        array( 'is_used' => 1, 'user_id' => $user_id ),
        array( 'code' => $code )
    );

    // Додаємо мета-поле для користувача: його код
    update_user_meta( $user_id, 'znahidka_code', $code );

    // Автоматично створюємо сторінку речі (Custom Post Type)
    znahidka_create_item_page( $user_id, $code );
}

function znahidka_create_item_page( $user_id, $code ) {
    $post_data = array(
        'post_title'   => 'Річ #' . $code,
        'post_content' => '[znahidka_item_form code="' . $code . '"]',
        'post_status'  => 'publish',
        'post_type'    => 'znahidka_item',
        'post_author'  => $user_id,
    );
    $post_id = wp_insert_post( $post_data );
    if ( $post_id ) {
        update_post_meta( $post_id, '_znahidka_code', $code );
        update_user_meta( $user_id, 'znahidka_item_id', $post_id );
    }
}

// ========================
// 3. РЕЄСТРАЦІЯ CUSTOM POST TYPE ДЛЯ РЕЧЕЙ
// ========================
add_action( 'init', 'znahidka_cpt' );
function znahidka_cpt() {
    register_post_type( 'znahidka_item',
        array(
            'labels' => array(
                'name'          => 'Речі',
                'singular_name' => 'Річ',
            ),
            'public'        => true,
            'has_archive'   => false,
            'supports'      => array( 'title', 'editor', 'author' ),
            'show_in_menu'  => 'edit.php?post_type=znahidka_item',
            'rewrite'       => array( 'slug' => 'item' ),
        )
    );
}

// ========================
// 4. ШОРТКОД ДЛЯ ФОРМИ РЕДАГУВАННЯ РЕЧІ (для власника)
// ========================
add_shortcode( 'znahidka_item_form', 'znahidka_item_form_shortcode' );
function znahidka_item_form_shortcode( $atts ) {
    $code = $atts['code'];
    $current_user = wp_get_current_user();
    $user_code = get_user_meta( $current_user->ID, 'znahidka_code', true );

    if ( $user_code != $code ) {
        return '<p>У вас немає доступу до цієї сторінки.</p>';
    }

    $item_id = get_user_meta( $current_user->ID, 'znahidka_item_id', true );
    $photos = get_post_meta( $item_id, 'znahidka_photos', true ) ?: array();
    $title = get_post_meta( $item_id, 'znahidka_title', true );
    $description = get_post_meta( $item_id, 'znahidka_description', true );
    $phone = get_post_meta( $item_id, 'znahidka_phone', true );
    $viber = get_post_meta( $item_id, 'znahidka_viber', true );
    $telegram = get_post_meta( $item_id, 'znahidka_telegram', true );
    $reward = get_post_meta( $item_id, 'znahidka_reward', true );

    ob_start();
    ?>
    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="znahidka_update_item" value="1">
        <input type="hidden" name="item_id" value="<?php echo $item_id; ?>">
        <p>
            <label>Назва речі:</label>
            <input type="text" name="title" value="<?php echo esc_attr( $title ); ?>" required>
        </p>
        <p>
            <label>Опис:</label>
            <textarea name="description"><?php echo esc_textarea( $description ); ?></textarea>
        </p>
        <p>
            <label>Телефон (альтернативний):</label>
            <input type="text" name="phone" value="<?php echo esc_attr( $phone ); ?>">
        </p>
        <p>
            <label>Viber:</label>
            <input type="text" name="viber" value="<?php echo esc_attr( $viber ); ?>">
        </p>
        <p>
            <label>Telegram:</label>
            <input type="text" name="telegram" value="<?php echo esc_attr( $telegram ); ?>">
        </p>
        <p>
            <label>Сума винагороди:</label>
            <input type="text" name="reward" value="<?php echo esc_attr( $reward ); ?>">
        </p>
        <p>
            <label>Фото (можна декілька):</label>
            <input type="file" name="znahidka_photos[]" multiple accept="image/*">
            <?php if ( $photos ): ?>
                <div>Поточні фото:</div>
                <?php foreach ( $photos as $photo_url ): ?>
                    <img src="<?php echo $photo_url; ?>" width="100">
                <?php endforeach; ?>
            <?php endif; ?>
        </p>
        <p><input type="submit" value="Зберегти"></p>
    </form>
    <?php
    return ob_get_clean();
}

// Обробка збереження форми
add_action( 'init', 'znahidka_save_item' );
function znahidka_save_item() {
    if ( isset( $_POST['znahidka_update_item'] ) ) {
        $item_id = intval( $_POST['item_id'] );
        update_post_meta( $item_id, 'znahidka_title', sanitize_text_field( $_POST['title'] ) );
        update_post_meta( $item_id, 'znahidka_description', sanitize_textarea_field( $_POST['description'] ) );
        update_post_meta( $item_id, 'znahidka_phone', sanitize_text_field( $_POST['phone'] ) );
        update_post_meta( $item_id, 'znahidka_viber', sanitize_text_field( $_POST['viber'] ) );
        update_post_meta( $item_id, 'znahidka_telegram', sanitize_text_field( $_POST['telegram'] ) );
        update_post_meta( $item_id, 'znahidka_reward', sanitize_text_field( $_POST['reward'] ) );

        // Обробка фото
        if ( ! empty( $_FILES['znahidka_photos']['name'][0] ) ) {
            require_once( ABSPATH . 'wp-admin/includes/file.php' );
            require_once( ABSPATH . 'wp-admin/includes/image.php' );
            $photo_urls = array();
            foreach ( $_FILES['znahidka_photos']['tmp_name'] as $key => $tmp_name ) {
                $file = array(
                    'name'     => $_FILES['znahidka_photos']['name'][$key],
                    'type'     => $_FILES['znahidka_photos']['type'][$key],
                    'tmp_name' => $tmp_name,
                    'error'    => $_FILES['znahidka_photos']['error'][$key],
                    'size'     => $_FILES['znahidka_photos']['size'][$key],
                );
                $upload = wp_handle_upload( $file, array( 'test_form' => false ) );
                if ( ! isset( $upload['error'] ) ) {
                    $photo_urls[] = $upload['url'];
                }
            }
            $existing = get_post_meta( $item_id, 'znahidka_photos', true ) ?: array();
            $all_photos = array_merge( $existing, $photo_urls );
            update_post_meta( $item_id, 'znahidka_photos', $all_photos );
        }
        wp_redirect( get_permalink( $item_id ) );
        exit;
    }
}

// ========================
// 5. ШОРТКОД ДЛЯ ПУБЛІЧНОГО ПЕРЕГЛЯДУ (для того хто знайшов)
// ========================
add_shortcode( 'znahidka_public_item', 'znahidka_public_item_shortcode' );
function znahidka_public_item_shortcode( $atts ) {
    $code = $atts['code'];
    global $wpdb;
    $table_codes = $wpdb->prefix . 'znahidka_codes';
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT user_id FROM $table_codes WHERE code = %s", $code ) );

    if ( ! $row ) {
        return '<p>Наклейки з таким кодом не існує.</p>';
    }

    $user_id = $row->user_id;
    $item_id = get_user_meta( $user_id, 'znahidka_item_id', true );
    $photos = get_post_meta( $item_id, 'znahidka_photos', true ) ?: array();
    $title = get_post_meta( $item_id, 'znahidka_title', true );
    $description = get_post_meta( $item_id, 'znahidka_description', true );
    $phone = get_post_meta( $item_id, 'znahidka_phone', true );
    $viber = get_post_meta( $item_id, 'znahidka_viber', true );
    $telegram = get_post_meta( $item_id, 'znahidka_telegram', true );
    $reward = get_post_meta( $item_id, 'znahidka_reward', true );

    ob_start();
    ?>
    <div class="znahidka-public-item">
        <h2><?php echo esc_html( $title ); ?></h2>
        <?php if ( $photos ): ?>
            <div class="znahidka-photos">
                <?php foreach ( $photos as $photo ): ?>
                    <img src="<?php echo $photo; ?>" width="150">
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <p><strong>Опис:</strong> <?php echo nl2br( esc_html( $description ) ); ?></p>
        <p><strong>Винагорода:</strong> <?php echo esc_html( $reward ); ?></p>
        <p><strong>Контакти:</strong><br>
        <?php if ( $phone ): ?>📞 Телефон: <?php echo esc_html( $phone ); ?><br><?php endif; ?>
        <?php if ( $viber ): ?>💬 Viber: <?php echo esc_html( $viber ); ?><br><?php endif; ?>
        <?php if ( $telegram ): ?>✈️ Telegram: <?php echo esc_html( $telegram ); ?><br><?php endif; ?>
        </p>

        <h3>Написати власнику</h3>
        <form method="post">
            <input type="hidden" name="znahidka_send_message" value="1">
            <input type="hidden" name="item_code" value="<?php echo esc_attr( $code ); ?>">
            <p><label>Ваше ім'я:</label> <input type="text" name="sender_name" required></p>
            <p><label>Ваш телефон/Telegram/Viber:</label> <input type="text" name="sender_contact" required></p>
            <p><label>Повідомлення:</label> <textarea name="message" required></textarea></p>
            <p><input type="submit" value="Надіслати"></p>
        </form>
    </div>
    <?php
    return ob_get_clean();
}

// Обробка форми повідомлень
add_action( 'init', 'znahidka_send_message' );
function znahidka_send_message() {
    if ( isset( $_POST['znahidka_send_message'] ) ) {
        global $wpdb;
        $table_messages = $wpdb->prefix . 'znahidka_messages';
        $wpdb->insert(
            $table_messages,
            array(
                'item_code'      => sanitize_text_field( $_POST['item_code'] ),
                'sender_name'    => sanitize_text_field( $_POST['sender_name'] ),
                'sender_contact' => sanitize_text_field( $_POST['sender_contact'] ),
                'message'        => sanitize_textarea_field( $_POST['message'] ),
            )
        );

        // Відправка email власнику
        global $wpdb;
        $table_codes = $wpdb->prefix . 'znahidka_codes';
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT user_id FROM $table_codes WHERE code = %s", $_POST['item_code'] ) );
        $user_id = $row->user_id;
        $user = get_userdata( $user_id );
        $to = $user->user_email;
        $subject = 'Хтось знайшов вашу річ #' . $_POST['item_code'];
        $message_body = "Вам повідомляють:\n\n" . $_POST['message'] . "\n\nЗв'язатися з знайшовшим:\n" . $_POST['sender_contact'];
        wp_mail( $to, $subject, $message_body );

        echo '<div class="notice-success">Дякуємо! Ваше повідомлення надіслано власнику.</div>';
    }
}

// ========================
// 6. ДОДАТКОВО: СТОРІНКА КОДУ (щоб ввести код наліпки)
// ========================
// Створюємо при активації сторінку "Перевірити код"
register_activation_hook( __FILE__, 'znahidka_create_check_page' );
function znahidka_create_check_page() {
    $page_title = 'Перевірити наліпку';
    $page_content = '[znahidka_code_check]';
    $page_check = get_page_by_title( $page_title );
    if ( ! $page_check ) {
        wp_insert_post( array(
            'post_title'   => $page_title,
            'post_content' => $page_content,
            'post_status'  => 'publish',
            'post_type'    => 'page',
        ) );
    }
}

add_shortcode( 'znahidka_code_check', 'znahidka_code_check_shortcode' );
function znahidka_code_check_shortcode() {
    if ( isset( $_POST['znahidka_check_code'] ) ) {
        $code = sanitize_text_field( $_POST['code'] );
        global $wpdb;
        $table_codes = $wpdb->prefix . 'znahidka_codes';
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT user_id FROM $table_codes WHERE code = %s", $code ) );
        if ( $row && $row->user_id ) {
            $permalink = home_url( '/item/' . $code );
            wp_redirect( $permalink );
            exit;
        } else {
            echo '<p style="color:red;">Код не знайдено або наліпка ще не активована.</p>';
        }
    }
    ?>
    <form method="post">
        <input type="hidden" name="znahidka_check_code" value="1">
        <p><label>Введіть код з наліпки:</label>
        <input type="text" name="code" placeholder="Наприклад 0001" required>
        <input type="submit" value="Перевірити"></p>
    </form>
    <?php
}

// ========================
// 7. ПЕРЕНАПРАВЛЕННЯ /item/0001 НА ПУБЛІЧНУ СТОРІНКУ
// ========================
add_action( 'template_redirect', 'znahidka_redirect_item' );
function znahidka_redirect_item() {
    if ( is_singular( 'znahidka_item' ) ) {
        global $post;
        $code = get_post_meta( $post->ID, '_znahidka_code', true );
        if ( $code ) {
            $page = get_page_by_title( 'Перевірити наліпку' );
            $url = home_url( '/проверка-наклейки/' ); // slug сторінки
            // Краще зробити окремий шаблон, але для простоти покажемо через шорткод
            wp_redirect( home_url( '?znahidka_public=1&code=' . $code ) );
            exit;
        }
    }
}

// Перехоплюємо спеціальний запит
add_action( 'init', 'znahidka_rewrite' );
function znahidka_rewrite() {
    add_rewrite_rule( '^item/([^/]+)/?', 'index.php?znahidka_item_code=$matches[1]', 'top' );
}
add_filter( 'query_vars', 'znahidka_query_vars' );
function znahidka_query_vars( $vars ) {
    $vars[] = 'znahidka_item_code';
    return $vars;
}
add_action( 'template_include', 'znahidka_template_include' );
function znahidka_template_include( $template ) {
    if ( get_query_var( 'znahidka_item_code' ) ) {
        $code = get_query_var( 'znahidka_item_code' );
        echo do_shortcode( '[znahidka_public_item code="' . esc_attr( $code ) . '"]' );
        exit;
    }
    return $template;
}
require_once __DIR__ . '/ua-repo-updater.php';
new UA_Repo_Updater( __FILE__, 'portallcomua/znahidka', 'znahidka', '1.0', 'znahidka.zip', 'Znahidka.org - Lost & Found' );
