<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;
use WP_Error;
use WP_User;

final class UserAbilities
{
    public static function register(): void
    {
        NativeResource::register(
            'users',
            NativeResource::common() + ['notify' => ['type' => 'boolean']],
            'List and inspect native users; create or update profiles. Notification is opt-in on creation. No password disclosure, deletion or role changes on existing accounts.',
            [self::class, 'inspect'],
            [self::class, 'manage'],
            static fn($input) => current_user_can('list_users')
        );
    }

    private static function profile(WP_User $user): array
    {
        return [
            'id' => $user->ID,
            'username' => $user->user_login,
            'email' => $user->user_email,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'display_name' => $user->display_name,
            'roles' => array_values($user->roles),
        ];
    }

    public static function inspect(mixed $input): array|WP_Error
    {
        try {
            $input = (array) $input;
            if (!current_user_can('list_users')) {
                throw new InvalidArgumentException('User listing permission denied.');
            }
            if (isset($input['id'])) {
                $user = get_userdata($input['id']);
                if (!$user || !current_user_can('edit_user', $user->ID)) {
                    throw new InvalidArgumentException('User permission denied.');
                }
                return NativeResource::document(self::profile($user), $input);
            }
            require_once ABSPATH . 'wp-admin/includes/user.php';
            $query = new \WP_User_Query([
                'number' => 20,
                'paged' => $input['page'] ?? 1,
                'search' => empty($input['search']) ? '' : '*' . $input['search'] . '*',
                'search_columns' => ['user_login', 'user_email', 'display_name'],
                'orderby' => 'ID',
                'order' => 'ASC',
            ]);
            return [
                'items' => array_map([self::class, 'profile'], $query->get_results()),
                'total' => $query->get_total(),
                'page' => $input['page'] ?? 1,
                'per_page' => 20,
                'has_more' => $query->get_total() > 20 * ($input['page'] ?? 1),
                'roles' => array_keys(get_editable_roles()),
            ];
        } catch (\Throwable $error) {
            return NativeResource::failure($error, null, false);
        }
    }

    public static function manage(mixed $input): array|WP_Error
    {
        $dispatched = false;
        $snapshot = null;
        try {
            $input = (array) $input;
            $create = ($input['action'] ?? '') === 'create';
            if (!$create && ($input['action'] ?? '') !== 'update') {
                throw new InvalidArgumentException('Only create and update are supported.');
            }
            if (!current_user_can('list_users') || ($create && !current_user_can('create_users'))) {
                throw new InvalidArgumentException('User management permission denied.');
            }
            require_once ABSPATH . 'wp-admin/includes/user.php';
            $fields = (array) ($input['fields'] ?? []);
            $allowed = ['email', 'first_name', 'last_name', 'display_name'];
            if ($create) {
                $allowed = array_merge($allowed, ['username', 'role']);
            }
            if (!$fields || array_diff(array_keys($fields), $allowed)) {
                throw new InvalidArgumentException('Unsupported user profile fields.');
            }
            foreach ($fields as $value) {
                if (!is_string($value) || strlen($value) > 250) {
                    throw new InvalidArgumentException('User profile fields must be bounded strings.');
                }
            }
            if (isset($fields['email']) && (!is_email($fields['email']) || sanitize_email($fields['email']) !== $fields['email'])) {
                throw new InvalidArgumentException('Invalid email address.');
            }
            $id = (int) ($input['id'] ?? 0);
            $payload = [];
            if ($create) {
                if ($id || is_multisite()) {
                    throw new InvalidArgumentException('User creation supports single-site WordPress only.');
                }
                $login = $fields['username'] ?? '';
                if (!$login || strlen($login) > 60 || !validate_username($login) || sanitize_user($login, true) !== $login || username_exists($login) || empty($fields['email']) || email_exists($fields['email'])) {
                    throw new InvalidArgumentException('Provide a unique valid username and email.');
                }
                $role = $fields['role'] ?? 'subscriber';
                if (!isset(get_editable_roles()[$role]) || ($role !== 'subscriber' && !current_user_can('promote_users'))) {
                    throw new InvalidArgumentException('Role assignment denied.');
                }
                $payload = ['user_login' => $login, 'role' => $role, 'user_pass' => wp_generate_password(32, true, true)];
            } else {
                $user = get_userdata($id);
                if (!$user || !current_user_can('edit_user', $id) || !empty($input['notify'])) {
                    throw new InvalidArgumentException('User update permission denied or unsupported notification.');
                }
                $before = self::profile($user);
                NativeResource::expect($before, $input);
                $payload = ['ID' => $id];
                if (isset($fields['email']) && email_exists($fields['email']) && (int) email_exists($fields['email']) !== $id) {
                    throw new InvalidArgumentException('Email already exists.');
                }
            }
            foreach (['email' => 'user_email', 'first_name' => 'first_name', 'last_name' => 'last_name', 'display_name' => 'display_name'] as $key => $native) {
                if (isset($fields[$key])) {
                    $payload[$native] = $key === 'email' ? $fields[$key] : sanitize_text_field($fields[$key]);
                }
            }
            if (!empty($input['dry_run'])) {
                return ['dry_run' => true, 'changed' => false];
            }
            if (!$create) {
                $snapshot = NativeResource::snapshot('users', (string) $id, $before);
            }
            MutationGuard::check();
            $dispatched = true;
            // wp_insert_user does not send the admin UI's new-user notification.
            $result = $create ? wp_insert_user(wp_slash($payload)) : wp_update_user(wp_slash($payload));
            if (is_wp_error($result)) {
                throw new InvalidArgumentException('Native user write failed.');
            }
            $after = self::profile(get_userdata($result));
            if ($create && !empty($input['notify'])) {
                wp_new_user_notification($result, null, 'user');
            }
            return ['id' => $result, 'document' => $after, 'revision' => NativeResource::revision($after), 'snapshot_id' => $snapshot, 'notification_requested' => $create && !empty($input['notify'])];
        } catch (\Throwable $error) {
            return NativeResource::failure($error, $snapshot, $dispatched);
        }
    }
}
