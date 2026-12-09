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
            NativeResource::common() + ['notify' => ['type' => 'boolean'], 'confirm_delete' => ['type' => 'boolean'], 'reassign' => ['type' => 'integer', 'minimum' => 1]],
            'List and inspect native users; create or update profiles. Notification is opt-in on creation. Supports role assignment, explicit password reset notifications and confirmed deletion with content reassignment. Never returns credentials.',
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

    private static function requireEditableRoles(WP_User $user): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        if (array_diff($user->roles, array_keys(get_editable_roles()))) {
            throw new InvalidArgumentException('Existing user roles are not editable.');
        }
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
            if (is_multisite()) {
                throw new InvalidArgumentException('User mutations are currently supported on single-site WordPress only.');
            }
            $action = $input['action'] ?? '';
            if (in_array($action, ['delete', 'reset-password'], true)) {
                return self::accountAction($input);
            }
            $create = $action === 'create';
            if (!$create && !in_array($action, ['update', 'restore'], true)) {
                throw new InvalidArgumentException('Only create and update are supported.');
            }
            if (!current_user_can('list_users') || ($create && !current_user_can('create_users'))) {
                throw new InvalidArgumentException('User management permission denied.');
            }
            require_once ABSPATH . 'wp-admin/includes/user.php';
            $fields = (array) ($input['fields'] ?? []);
            if ($action === 'restore') {
                $target = get_userdata((int) ($input['id'] ?? 0));
                if (!$target || !current_user_can('edit_user', $target->ID) || $fields || empty($input['snapshot_id'])) {
                    throw new InvalidArgumentException('Restore requires an editable user and matching snapshot.');
                }
                self::requireEditableRoles($target);
                $saved = NativeResource::restore('users', $input['snapshot_id'], (string) $target->ID);
                $fields = array_intersect_key($saved, array_flip(['email', 'first_name', 'last_name', 'display_name']));
                if ($saved['roles'] !== array_values($target->roles)) {
                    if (count($saved['roles']) !== 1) {
                        throw new InvalidArgumentException('Restoring multiple or empty roles is not supported.');
                    }
                    $fields['role'] = $saved['roles'][0];
                }
            }
            $allowed = ['email', 'first_name', 'last_name', 'display_name', 'role'];
            if ($create) {
                $allowed = array_merge($allowed, ['username', 'password']);
            }
            if (!$fields || array_diff(array_keys($fields), $allowed)) {
                throw new InvalidArgumentException('Unsupported user profile fields.');
            }
            foreach ($fields as $value) {
                if (!is_string($value) || strlen($value) > 250) {
                    throw new InvalidArgumentException('User profile fields must be bounded strings.');
                }
            }
            if (isset($fields['email']) && $fields['email'] !== '' && (!is_email($fields['email']) || sanitize_email($fields['email']) !== $fields['email'])) {
                throw new InvalidArgumentException('Invalid email address.');
            }
            $id = (int) ($input['id'] ?? 0);
            $payload = [];
            if ($create) {
                if ($id || is_multisite()) {
                    throw new InvalidArgumentException('User creation supports single-site WordPress only.');
                }
                $login = $fields['username'] ?? '';
                if (!$login || strlen($login) > 60 || !validate_username($login) || sanitize_user($login, true) !== $login || username_exists($login) || (!empty($fields['email']) && email_exists($fields['email']))) {
                    throw new InvalidArgumentException('Provide a unique valid username and, if supplied, a unique email.');
                }
                if (!empty($input['notify']) && empty($fields['email'])) {
                    throw new InvalidArgumentException('Welcome notification requires an email address.');
                }
                $role = $fields['role'] ?? 'subscriber';
                if (!isset(get_editable_roles()[$role]) || ($role !== 'subscriber' && !current_user_can('promote_users'))) {
                    throw new InvalidArgumentException('Role assignment denied.');
                }
                $payload = ['user_login' => $login, 'role' => $role, 'user_pass' => $fields['password'] ?? wp_generate_password(32, true, true)];
                $fields['role'] = $role;
            } else {
                $user = get_userdata($id);
                if (!$user || !current_user_can('edit_user', $id) || !empty($input['notify'])) {
                    throw new InvalidArgumentException('User update permission denied or unsupported notification.');
                }
                self::requireEditableRoles($user);
                $before = self::profile($user);
                NativeResource::expect($before, $input);
                $payload = ['ID' => $id];
                if (isset($fields['role'])) {
                    if (count($user->roles) !== 1) {
                        throw new InvalidArgumentException('Role replacement requires exactly one existing role.');
                    }
                    if ($id === get_current_user_id() || !current_user_can('promote_user', $id) || !isset(get_editable_roles()[$fields['role']])) {
                        throw new InvalidArgumentException('Role assignment denied.');
                    }
                    $payload['role'] = $fields['role'];
                }
                if (isset($fields['email']) && email_exists($fields['email']) && (int) email_exists($fields['email']) !== $id) {
                    throw new InvalidArgumentException('Email already exists.');
                }
            }
            foreach (['email' => 'user_email', 'first_name' => 'first_name', 'last_name' => 'last_name', 'display_name' => 'display_name'] as $key => $native) {
                if (isset($fields[$key])) {
                    $payload[$native] = $key === 'email' ? $fields[$key] : sanitize_text_field($fields[$key]);
                }
            }
            if ($create && isset($fields['password']) && strlen($fields['password']) < 12) {
                throw new InvalidArgumentException('Explicit passwords must contain at least 12 characters.');
            }
            if (!empty($input['dry_run'])) {
                return ['dry_run' => true, 'changed' => false];
            }
            if (!$create) {
                clean_user_cache($id);
                NativeResource::expect(self::profile(get_userdata($id)), $input);
                $snapshot = NativeResource::snapshot('users', (string) $id, $before);
            }
            MutationGuard::check();
            $dispatched = true;
            // wp_insert_user does not send the admin UI's new-user notification.
            $result = $create ? wp_insert_user(wp_slash($payload)) : wp_update_user(wp_slash($payload));
            if (is_wp_error($result)) {
                throw new InvalidArgumentException('Native user write failed.');
            }
            clean_user_cache($result);
            $after = self::profile(get_userdata($result));
            foreach ($fields as $key => $value) {
                if ($key === 'password') {
                    continue;
                }
                if ($key === 'role' ? !in_array($value, $after['roles'], true) : ($after[$key] ?? null) !== ($key === 'email' || $key === 'username' ? $value : sanitize_text_field($value))) {
                    throw new InvalidArgumentException('Native user verification failed.');
                }
            }
            if ($create && !empty($input['notify'])) {
                wp_new_user_notification($result, null, 'user');
            }
            return ['id' => $result, 'document' => $after, 'revision' => NativeResource::revision($after), 'snapshot_id' => $snapshot, 'notification_requested' => $create && !empty($input['notify'])];
        } catch (\Throwable $error) {
            return NativeResource::failure($error, $snapshot, $dispatched);
        }
    }

    private static function accountAction(array $input): array|WP_Error
    {
        $dispatched = false;
        try {
            $id = (int) ($input['id'] ?? 0);
            $user = get_userdata($id);
            if (!$user || !current_user_can('list_users') || !current_user_can('edit_user', $id)) {
                throw new InvalidArgumentException('User permission denied.');
            }
            self::requireEditableRoles($user);
            NativeResource::expect(self::profile($user), $input);
            $delete = $input['action'] === 'delete';
            if ($delete) {
                $recipient = (int) ($input['reassign'] ?? 0);
                if (is_multisite() || $id === get_current_user_id() || !current_user_can('delete_user', $id) || empty($input['confirm_delete']) || !$recipient || $recipient === $id || !get_userdata($recipient) || !current_user_can('edit_user', $recipient)) {
                    throw new InvalidArgumentException('Deletion requires permission, explicit confirmation and a different valid content recipient on single-site WordPress.');
                }
            } elseif (empty($input['notify']) || !is_email($user->user_email)) {
                throw new InvalidArgumentException('Password reset requires an email address and explicit notification consent.');
            }
            if (!empty($input['dry_run'])) {
                return ['dry_run' => true, 'changed' => false];
            }
            MutationGuard::check();
            $dispatched = true;
            if ($delete) {
                require_once ABSPATH . 'wp-admin/includes/user.php';
                if (!wp_delete_user($id, $recipient) || get_userdata($id)) {
                    throw new InvalidArgumentException('Native user deletion failed.');
                }
                return ['id' => $id, 'deleted' => true, 'reassign' => $recipient];
            }
            $result = retrieve_password($user->user_login);
            if (is_wp_error($result) || !$result) {
                throw new InvalidArgumentException('Native password reset request failed.');
            }
            return ['id' => $id, 'notification_requested' => true];
        } catch (\Throwable $error) {
            return NativeResource::failure($error, null, $dispatched);
        }
    }
}
