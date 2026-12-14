<?php

final class Rpc
{
    const PRE_AUTH = array('login', 'clinic-signup', 'forgot-password', 'reset-password');

    const TABLES = array(
        'client' => 'clients', 'pet' => 'pets', 'service' => 'services',
        'product' => 'products', 'vendor' => 'vendors', 'employee' => 'employees',
        'appointment' => 'appointments', 'expense' => 'expenses',
        'expense-categor' => 'expense_categories', 'coupon' => 'coupons',
        'reminder' => 'reminders', 'form' => 'forms', 'branch' => 'branches',
        'user' => 'users', 'invoice' => 'billing', 'quick-bill' => 'billing',
        'grooming' => 'services', 'soap-note' => 'soap_notes',
        'vaccination' => 'vaccinations', 'deworming' => 'dewormings',
        'prescription' => 'prescriptions', 'lab-result' => 'lab_test_results',
        'report' => 'lab_reports', 'procedure' => 'procedures',
        'body-weight-record' => 'body_weight_records',
        'veterinarian' => 'employees', 'cage-type' => 'cage_types',
    );

    /** @return array{0:int,1:array} */
    public static function handle($channel, array $args, array $body)
    {
        $first = isset($args[0]) ? $args[0] : null;
        $second = isset($args[1]) ? $args[1] : null;
        $user = self::authenticate($body);

        if (!in_array($channel, self::PRE_AUTH, true) && $user === null) {
            return array(401, array('ok' => false, 'error' => array(
                'code' => 'UNAUTHORIZED', 'message' => 'Please sign in to continue.',
            )));
        }

        try {
            switch ($channel) {
                case 'login':
                    $result = self::login($args);
                    break;
                case 'clinic-signup':
                    $result = self::signup($args);
                    break;
                case 'forgot-password':
                case 'reset-password':
                    $result = array('success' => true, 'message' => 'Done');
                    break;
                case 'get-session':
                case 'resume-session':
                    $result = $user;
                    break;
                case 'logout':
                    $result = self::logout($body);
                    break;
                case 'change-password':
                    $result = self::changePassword($args, $user);
                    break;
                case 'update-profile':
                    $result = self::updateProfile($args, $user);
                    break;
                case 'get-time-format':
                    $result = array('use12Hour' => false);
                    break;
                case 'get-discount-range':
                    $result = array('min' => 0, 'max' => 50);
                    break;
                case 'list-plans':
                    $result = array();
                    break;
                case 'get-branding-settings':
                case 'branding-get':
                    $result = self::branding($user);
                    break;
                case 'set-branding-settings':
                case 'branding-update':
                    $result = self::saveBranding($args, $user);
                    break;
                case 'patients-get-species':
                    $result = array('data' => Db::all('SELECT DISTINCT species FROM pets ORDER BY species'));
                    break;
                case 'get-veterinarians':
                    $result = array('success' => true, 'veterinarians' => Db::all('SELECT * FROM employees ORDER BY name'));
                    break;
                default:
                    $result = self::generic($channel, $first, $second);
            }
            return array(200, array('ok' => true, 'result' => $result));
        } catch (Throwable $e) {
            return array(200, array('ok' => true, 'result' => array(
                'success' => false, 'message' => $e->getMessage(),
            )));
        }
    }

    private static function authenticate(array $body)
    {
        $token = isset($body['session']['tokens']['accessToken']) ? $body['session']['tokens']['accessToken'] : null;
        if (!is_string($token) || $token === '') {
            return null;
        }
        $row = Db::one(
            'SELECT u.* FROM auth_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.token = ? AND t.expires_at > ? LIMIT 1',
            array($token, date('Y-m-d H:i:s'))
        );
        return $row === null ? null : self::localUser($row);
    }

    private static function localUser(array $row)
    {
        $clinic = Db::one('SELECT * FROM clinics WHERE id = ?', array(isset($row['clinic_id']) ? $row['clinic_id'] : 1));
        if ($clinic === null) {
            $clinic = array();
        }
        $settings = Db::one('SELECT * FROM clinic_settings ORDER BY id LIMIT 1');
        if ($settings === null) {
            $settings = array();
        }
        $role = isset($row['role']) ? $row['role'] : 'USER';
        return array(
            'id' => $row['id'],
            'name' => $row['name'],
            'username' => $row['username'],
            'email' => $row['email'],
            'isPlatformAdmin' => false,
            'organization_name' => isset($clinic['clinic_name']) ? $clinic['clinic_name'] : null,
            'clinic_id' => isset($row['clinic_id']) ? $row['clinic_id'] : 1,
            'clinic_slug' => isset($clinic['slug']) ? $clinic['slug'] : null,
            'role' => $role === 'USER' ? 'user' : 'admin',
            'membership_role' => $role,
            'branch_id' => null,
            'access_blocked' => null,
            'clinic_logo' => isset($settings['logo_url']) ? $settings['logo_url'] : null,
            'clinic_color' => isset($settings['brand_color']) ? $settings['brand_color'] : null,
            'clinic_address' => isset($settings['address']) ? $settings['address'] : null,
            'clinic_phone' => isset($settings['phone']) ? $settings['phone'] : null,
            'clinic_tagline' => isset($settings['tagline']) ? $settings['tagline'] : null,
            'clinic_powered_by' => isset($settings['powered_by']) ? $settings['powered_by'] : null,
        );
    }

    private static function login(array $args)
    {
        $payload = isset($args[0]) ? $args[0] : array();
        $identifier = isset($payload['identifier']) ? $payload['identifier'] : (isset($payload['username']) ? $payload['username'] : '');
        $password = isset($payload['password']) ? $payload['password'] : '';
        $row = Db::one('SELECT * FROM users WHERE username = ? OR email = ? LIMIT 1', array($identifier, $identifier));

        if ($row === null || !password_verify((string) $password, $row['password'])) {
            return array('success' => false, 'message' => 'Invalid username or password');
        }

        $access = bin2hex(random_bytes(32));
        $refresh = bin2hex(random_bytes(32));
        Db::run('DELETE FROM auth_tokens WHERE user_id = ?', array($row['id']));
        Db::insert('auth_tokens', array(
            'user_id' => $row['id'], 'token' => $access,
            'refresh_token' => $refresh, 'expires_at' => date('Y-m-d H:i:s', time() + 30 * 86400),
        ));
        return array(
            'success' => true,
            'message' => 'Login successful',
            'user' => self::localUser($row),
            'tokens' => array('accessToken' => $access, 'refreshToken' => $refresh),
        );
    }

    private static function signup(array $args)
    {
        $p = isset($args[0]) ? $args[0] : array();
        $name = isset($p['name']) ? $p['name'] : (isset($p['clinicName']) ? $p['clinicName'] : 'My Clinic');
        $username = isset($p['username']) ? $p['username'] : (isset($p['email']) ? $p['email'] : '');
        $password = isset($p['password']) ? $p['password'] : '';
        if ($username === '' || $password === '') {
            return array('success' => false, 'message' => 'Username and password are required');
        }
        if (Db::one('SELECT id FROM users WHERE username = ? OR email = ?', array($username, $username))) {
            return array('success' => false, 'message' => 'Account already exists');
        }
        $clinicId = Db::insert('clinics', array(
            'clinic_name' => $name,
            'slug' => substr(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), 0, 80),
        ));
        Db::insert('clinic_settings', array('clinic_name' => $name));
        $userId = Db::insert('users', array(
            'name' => $name, 'username' => $username,
            'email' => isset($p['email']) ? $p['email'] : $username,
            'password' => password_hash($password, PASSWORD_DEFAULT), 'role' => 'OWNER', 'clinic_id' => $clinicId,
        ));
        $row = Db::one('SELECT * FROM users WHERE id = ?', array($userId));
        $access = bin2hex(random_bytes(32));
        $refresh = bin2hex(random_bytes(32));
        Db::insert('auth_tokens', array(
            'user_id' => $userId, 'token' => $access,
            'refresh_token' => $refresh, 'expires_at' => date('Y-m-d H:i:s', time() + 30 * 86400),
        ));
        return array(
            'success' => true, 'message' => 'Clinic created successfully',
            'user' => self::localUser($row),
            'tokens' => array('accessToken' => $access, 'refreshToken' => $refresh),
        );
    }

    private static function logout(array $body)
    {
        $token = isset($body['session']['tokens']['accessToken']) ? $body['session']['tokens']['accessToken'] : null;
        if (is_string($token)) {
            Db::run('DELETE FROM auth_tokens WHERE token = ?', array($token));
        }
        return true;
    }

    private static function changePassword(array $args, array $user)
    {
        $p = isset($args[0]) ? $args[0] : array();
        $row = Db::one('SELECT * FROM users WHERE id = ?', array($user['id']));
        $current = isset($p['currentPassword']) ? $p['currentPassword'] : '';
        if ($row === null || !password_verify((string) $current, $row['password'])) {
            return array('success' => false, 'message' => 'Current password is incorrect');
        }
        $new = isset($p['newPassword']) ? $p['newPassword'] : '';
        Db::run('UPDATE users SET password = ? WHERE id = ?', array(password_hash($new, PASSWORD_DEFAULT), $user['id']));
        return array('success' => true, 'message' => 'Password changed successfully');
    }

    private static function updateProfile(array $args, array $user)
    {
        $p = isset($args[0]) ? $args[0] : array();
        $data = array();
        if (isset($p['name'])) {
            $data['name'] = $p['name'];
        }
        if (isset($p['username'])) {
            $data['username'] = $p['username'];
        }
        Db::update('users', $data, 'id = :id', array('id' => $user['id']));
        return array('success' => true, 'message' => 'Profile updated successfully');
    }

    private static function branding(array $user)
    {
        $s = Db::one('SELECT * FROM clinic_settings ORDER BY id LIMIT 1');
        if ($s === null) {
            $s = array();
        }
        return array('success' => true, 'data' => $s, 'settings' => $s);
    }

    private static function saveBranding(array $args, array $user)
    {
        $p = isset($args[0]) ? $args[0] : array();
        $data = array();
        foreach (array('clinic_name', 'brand_color', 'logo_url', 'address', 'phone', 'tagline', 'powered_by') as $key) {
            if (array_key_exists($key, $p)) {
                $data[$key] = $p[$key];
            }
        }
        $s = Db::one('SELECT * FROM clinic_settings ORDER BY id LIMIT 1');
        if ($s === null) {
            Db::insert('clinic_settings', $data);
        } else {
            Db::update('clinic_settings', $data, 'id = :id', array('id' => $s['id']));
        }
        $row = Db::one('SELECT * FROM users WHERE id = ?', array($user['id']));
        return array('success' => true, 'message' => 'Branding updated', 'user' => self::localUser($row));
    }

    /** Wide generic CRUD layer covering most list/add/edit/delete channels. */
    private static function generic($channel, $first, $second)
    {
        $table = self::tableFor($channel);
        if ($table === null) {
            return array('success' => false, 'message' => 'Channel not available in PHP build: '.$channel);
        }

        if (preg_match('/^(retrieve|get|list|search|patients-get|records-get|boarding-get)-/', $channel)) {
            $where = '1 = 1';
            $params = array();
            if (is_numeric($first)) {
                $column = str_contains($channel, 'client') ? 'client_id' : (str_contains($channel, 'pet') ? 'pet_id' : 'id');
                if (in_array($column, Db::columns($table), true)) {
                    $where = $column.' = :filter';
                    $params['filter'] = $first;
                }
            }
            $rows = Db::all('SELECT * FROM `'.$table.'` WHERE '.$where.' ORDER BY id DESC LIMIT 500', $params);
            $out = array('success' => true, 'data' => $rows, 'total' => count($rows), 'page' => 1, 'totalPages' => 1);
            $key = rtrim($table, 's');
            $out[$table] = $rows;
            $out[$key.'s'] = $rows;
            if ($table === 'clients') {
                $out['pets'] = array();
            }
            return $out;
        }

        if (preg_match('/^(add|create|insert|records-add|boarding-add)-/', $channel)) {
            if (is_array($first)) {
                $data = $first;
            } elseif (is_array($second)) {
                $data = $second;
            } else {
                $data = array();
            }
            $id = Db::insert($table, $data);
            return array(
                'success' => true, 'message' => 'Saved successfully', 'id' => $id,
                'clientId' => $id, 'petId' => $id, 'appointmentId' => $id,
            );
        }

        if (preg_match('/^(update|edit|set|records-update|boarding-update)-/', $channel)) {
            list($id, $data) = self::idAndData($first, $second);
            if ($id === null) {
                return array('success' => false, 'message' => 'Missing id');
            }
            Db::update($table, $data, 'id = :id', array('id' => $id));
            return array('success' => true, 'message' => 'Updated successfully');
        }

        if (preg_match('/^(delete|remove|records-delete|boarding-delete)-/', $channel)) {
            $id = is_array($first) ? (isset($first['id']) ? $first['id'] : null) : $first;
            if ($id === null) {
                return array('success' => false, 'message' => 'Missing id');
            }
            Db::delete($table, 'id = :id', array('id' => $id));
            return array('success' => true, 'message' => 'Deleted successfully');
        }

        return array('success' => false, 'message' => 'Channel not available in PHP build: '.$channel);
    }

    private static function idAndData($first, $second)
    {
        if (is_numeric($first) && is_array($second)) {
            return array($first, $second);
        }
        if (is_array($first)) {
            $id = isset($first['id']) ? $first['id'] : null;
            unset($first['id']);
            return array($id, $first);
        }
        return array(null, array());
    }

    private static function tableFor($channel)
    {
        foreach (self::TABLES as $needle => $table) {
            if (str_contains($channel, $needle)) {
                return $table;
            }
        }
        return null;
    }
}
