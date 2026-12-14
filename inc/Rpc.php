<?php

/** A failure whose message is safe to show the user. */
final class RpcError extends RuntimeException
{
}

final class Rpc
{
    const PRE_AUTH = array('login', 'clinic-signup', 'forgot-password', 'reset-password');

    /** Roles that may manage users, branding and clinic settings. */
    const PRIVILEGED = array('OWNER', 'ADMIN');

    /** Columns a client can never write through the generic layer. */
    const PROTECTED_COLUMNS = array('id', 'clinic_id', 'created_at', 'updated_at');

    const MIN_PASSWORD = 8;

    /** Each table's "<entity>_id" alias, which the app reads on list rows. */
    const ID_ALIASES = array(
        'clients' => 'client_id', 'pets' => 'pet_id', 'employees' => 'employee_id',
        'services' => 'service_id', 'products' => 'product_id', 'vendors' => 'vendor_id',
        'appointments' => 'appointment_id', 'coupons' => 'coupon_id', 'reminders' => 'reminder_id',
        'forms' => 'form_id', 'branches' => 'branch_id', 'users' => 'user_id', 'billing' => 'billing_id',
        'soap_notes' => 'soap_note_id', 'boarding_stays' => 'stay_id', 'cage_types' => 'cage_type_id',
        'expense_categories' => 'category_id', 'expenses' => 'expense_id',
    );

    /** Foreign-key style columns, checked so a clinic cannot point at another clinic's rows. */
    const REFERENCES = array(
        'client_id' => 'clients', 'pet_id' => 'pets', 'appointment_id' => 'appointments',
        'vendor_id' => 'vendors', 'product_id' => 'products', 'service_id' => 'services',
        'stay_id' => 'boarding_stays', 'boarding_stay_id' => 'boarding_stays', 'form_id' => 'forms',
        'cage_type_id' => 'cage_types', 'cage_unit_id' => 'cage_units', 'category_id' => 'expense_categories',
        'purchase_id' => 'vendor_purchases', 'billing_id' => 'billing', 'prescription_id' => 'prescriptions',
        'procedure_id' => 'procedures', 'soap_note_id' => 'soap_notes', 'branch_id' => 'branches',
        'medication_id' => 'boarding_medications',
    );

    /** Columns searched by a list call's text query. */
    const SEARCH = array(
        'clients' => array('client_name', 'contact_number', 'address'),
        'pets' => array('pet_name', 'species', 'breed'),
        'employees' => array('name', 'position', 'designation', 'contact'),
        'services' => array('name', 'category'),
        'products' => array('name', 'barcode_number', 'category'),
        'vendors' => array('vendor_name', 'contact_person', 'contact_number', 'email'),
        'coupons' => array('code'),
        'billing' => array('customer_name', 'customer_phone', 'pet_name', 'invoice_no'),
        'expenses' => array('name', 'notes'),
        'forms' => array('name'),
        'reminders' => array('pet_name', 'client_name', 'note'),
        'users' => array('name', 'username', 'email'),
        'branches' => array('branch_name', 'address'),
    );

    /**
     * Explicit channel routing. Every entry names its table, so a channel can
     * never fall onto the wrong table by a substring match.
     * op: list | one | create | update | delete. opts:
     *   by    => column the first argument filters on (list/one)
     *   key   => extra response key the screen reads the rows from
     *   set   => fixed column values (create/update) or filters (list)
     */
    const ROUTES = array(
        // Clients and pets
        'retrieve-clients' => array('list', 'clients', array('key' => 'clients', 'withPets' => true)),
        'search-clients' => array('list', 'clients', array('key' => 'clients')),
        'add-client' => array('create', 'clients'),
        'update-client' => array('update', 'clients'),
        'delete-client' => array('delete', 'clients'),
        'retrieve-pets-by-client' => array('list', 'pets', array('by' => 'client_id', 'key' => 'pets')),
        'get-client-pets' => array('list', 'pets', array('by' => 'client_id', 'key' => 'pets')),
        'add-pet' => array('create', 'pets'),
        'update-pet' => array('update', 'pets'),
        'delete-pet' => array('delete', 'pets'),
        'patients-get-pet' => array('one', 'pets', array('by' => 'id')),
        // Staff
        'retrieve-employees' => array('list', 'employees', array('key' => 'employees')),
        'add-employee' => array('create', 'employees'),
        'edit-employee' => array('update', 'employees'),
        'delete-employee' => array('delete', 'employees'),
        // Services and grooming
        'retrieve-services' => array('list', 'services', array('key' => 'services')),
        'get-services' => array('list', 'services', array('key' => 'services')),
        'add-service' => array('create', 'services'),
        'edit-service' => array('update', 'services'),
        'delete-service' => array('delete', 'services'),
        'retrieve-grooming' => array('list', 'services', array('key' => 'services', 'set' => array('is_grooming' => 1))),
        'add-grooming' => array('create', 'services', array('set' => array('is_grooming' => 1))),
        'edit-grooming' => array('update', 'services', array('set' => array('is_grooming' => 1))),
        // Products and vendors
        'retrieve-products' => array('list', 'products', array('key' => 'products')),
        'search-products' => array('list', 'products', array('key' => 'products')),
        'search-products-by-category' => array('list', 'products', array('key' => 'products', 'categoryArg' => 1)),
        'add-product' => array('create', 'products'),
        'edit-product' => array('update', 'products'),
        'delete-product' => array('delete', 'products'),
        'retrieve-vendors' => array('list', 'vendors', array('key' => 'vendors')),
        'retrieve-vendors-page' => array('list', 'vendors', array('key' => 'vendors')),
        'add-vendor' => array('create', 'vendors'),
        'edit-vendor' => array('update', 'vendors'),
        'delete-vendor' => array('delete', 'vendors'),
        'retrieve-vendor-settlements' => array('list', 'vendor_settlements', array('by' => 'vendor_id', 'key' => 'settlements')),
        'create-vendor-settlement' => array('create', 'vendor_settlements'),
        'retrieve-vendor-purchases' => array('list', 'vendor_purchases', array('by' => 'vendor_id', 'key' => 'purchases')),
        'add-vendor-purchase' => array('create', 'vendor_purchases', array('items' => array('vendor_purchase_items', 'purchase_id'))),
        'delete-vendor-purchase' => array('delete', 'vendor_purchases'),
        // Coupons
        'retrieve-coupons' => array('list', 'coupons', array('key' => 'coupons')),
        'add-coupon' => array('create', 'coupons'),
        'edit-coupon' => array('update', 'coupons'),
        'delete-coupon' => array('delete', 'coupons'),
        // Appointments
        'get-appointments' => array('list', 'appointments', array('key' => 'appointments')),
        'create-appointment' => array('create', 'appointments', array('items' => array('appointment_services', 'appointment_id', 'services'))),
        'update-appointment' => array('update', 'appointments'),
        'delete-appointment' => array('delete', 'appointments'),
        'get-appointment-for-billing' => array('one', 'appointments', array('by' => 'id')),
        'add-service-to-appointment' => array('create', 'appointment_services'),
        'update-appointment-service' => array('update', 'appointment_services'),
        'remove-appointment-service' => array('delete', 'appointment_services'),
        'get-appointment-products' => array('list', 'appointment_products', array('by' => 'appointment_id', 'key' => 'products')),
        'get-appointment-products-display' => array('list', 'appointment_products', array('by' => 'appointment_id', 'key' => 'products')),
        'add-appointment-product' => array('create', 'appointment_products'),
        'remove-appointment-product' => array('delete', 'appointment_products'),
        // Quick bills
        'get-quick-bills' => array('list', 'billing', array('key' => 'bills')),
        'update-quick-bill' => array('update', 'billing'),
        'delete-quick-bill' => array('delete', 'billing'),
        // Reminders
        'get-reminders' => array('list', 'reminders', array('key' => 'reminders')),
        'add-reminder' => array('create', 'reminders'),
        'update-reminder' => array('update', 'reminders'),
        'delete-reminder-by-id' => array('delete', 'reminders'),
        // Expenses
        'get-expense-categories' => array('list', 'expense_categories', array('key' => 'categories')),
        'add-expense-category' => array('create', 'expense_categories'),
        'update-expense-category' => array('update', 'expense_categories'),
        'delete-expense-category' => array('delete', 'expense_categories'),
        'get-expenses' => array('list', 'expenses', array('key' => 'expenses')),
        'get-expenses-list' => array('list', 'expenses', array('key' => 'expenses')),
        'add-expense' => array('create', 'expenses'),
        'update-expense' => array('update', 'expenses'),
        'delete-expense' => array('delete', 'expenses'),
        // Forms
        'list-forms' => array('list', 'forms', array('key' => 'forms')),
        'create-form' => array('create', 'forms', array('items' => array('form_pages', 'form_id', 'pages'))),
        'update-form' => array('update', 'forms'),
        'delete-form' => array('delete', 'forms'),
        // Branches
        'branches-get-all' => array('list', 'branches', array('key' => 'branches')),
        'branches-add' => array('create', 'branches'),
        'branches-update' => array('update', 'branches'),
        'branches-update-contact-info' => array('update', 'branches'),
        'branches-delete' => array('delete', 'branches'),
        // Medical records (read by pet id)
        'records-get-soap-notes' => array('list', 'soap_notes', array('by' => 'pet_id')),
        'patients-get-soap-notes' => array('list', 'soap_notes', array('by' => 'pet_id')),
        'records-get-soap-note-by-appointment' => array('one', 'soap_notes', array('by' => 'appointment_id')),
        'records-add-soap-note' => array('create', 'soap_notes'),
        'records-update-soap-note' => array('update', 'soap_notes'),
        'records-delete-soap-note' => array('delete', 'soap_notes'),
        'records-get-vaccinations' => array('list', 'vaccinations', array('by' => 'pet_id')),
        'records-add-vaccination' => array('create', 'vaccinations'),
        'records-update-vaccination' => array('update', 'vaccinations'),
        'records-delete-vaccination' => array('delete', 'vaccinations'),
        'records-get-dewormings' => array('list', 'dewormings', array('by' => 'pet_id')),
        'records-add-deworming' => array('create', 'dewormings'),
        'records-update-deworming' => array('update', 'dewormings'),
        'records-delete-deworming' => array('delete', 'dewormings'),
        'records-get-prescriptions' => array('list', 'prescriptions', array('by' => 'pet_id')),
        'records-add-prescription' => array('create', 'prescriptions', array('items' => array('prescription_medications', 'prescription_id', 'medications'))),
        'records-update-prescription' => array('update', 'prescriptions'),
        'records-delete-prescription' => array('delete', 'prescriptions'),
        'records-get-lab-results' => array('list', 'lab_test_results', array('by' => 'pet_id')),
        'records-add-lab-result' => array('create', 'lab_test_results'),
        'records-update-lab-result' => array('update', 'lab_test_results'),
        'records-delete-lab-result' => array('delete', 'lab_test_results'),
        'records-get-procedures' => array('list', 'procedures', array('by' => 'pet_id')),
        'records-add-procedure' => array('create', 'procedures', array('items' => array('procedure_materials', 'procedure_id', 'materials'))),
        'records-update-procedure' => array('update', 'procedures'),
        'records-delete-procedure' => array('delete', 'procedures'),
        'records-get-body-weight-records' => array('list', 'body_weight_records', array('by' => 'pet_id')),
        'records-add-body-weight-record' => array('create', 'body_weight_records'),
        'records-update-body-weight-record' => array('update', 'body_weight_records'),
        'records-delete-body-weight-record' => array('delete', 'body_weight_records'),
        'records-get-reports' => array('list', 'lab_reports', array('by' => 'pet_id')),
        'records-add-report' => array('create', 'lab_reports'),
        'records-update-report' => array('update', 'lab_reports'),
        'records-delete-report' => array('delete', 'lab_reports'),
        // Boarding
        'boarding-get-cage-types' => array('list', 'cage_types', array('key' => 'cageTypes')),
        'boarding-add-cage-type' => array('create', 'cage_types'),
        'boarding-update-cage-type' => array('update', 'cage_types'),
        'boarding-delete-cage-type' => array('delete', 'cage_types'),
        'boarding-get-cage-units' => array('list', 'cage_units', array('by' => 'cage_type_id', 'key' => 'units')),
        'boarding-get-stays-for-pet' => array('list', 'boarding_stays', array('by' => 'pet_id', 'key' => 'stays')),
        'boarding-get-stay' => array('one', 'boarding_stays', array('by' => 'id')),
        'boarding-create-stay' => array('create', 'boarding_stays'),
        'boarding-update-stay' => array('update', 'boarding_stays'),
        'boarding-delete-stay' => array('delete', 'boarding_stays'),
        'boarding-get-medications' => array('list', 'boarding_medications', array('by' => 'stay_id', 'key' => 'medications')),
        'boarding-add-medication' => array('create', 'boarding_medications'),
        'boarding-get-care-log' => array('list', 'boarding_care_log', array('by' => 'stay_id', 'key' => 'log')),
        'boarding-log-feeding' => array('create', 'boarding_care_log', array('set' => array('log_type' => 'feeding'))),
        'boarding-log-medication-administered' => array('create', 'boarding_care_log', array('set' => array('log_type' => 'medication'))),
    );

    /** @return array{0:int,1:array} */
    public static function handle($channel, array $args, array $body)
    {
        try {
            Db::migrate();
            $user = self::authenticate($body);
        } catch (Throwable $e) {
            error_log('PodVet RPC startup: '.$e->getMessage());
            return array(500, array('ok' => false, 'error' => array(
                'code' => 'SERVER_ERROR', 'message' => 'The server could not reach its database.',
            )));
        }

        if (!in_array($channel, self::PRE_AUTH, true) && $user === null) {
            return array(401, array('ok' => false, 'error' => array(
                'code' => 'UNAUTHORIZED', 'message' => 'Please sign in to continue.',
            )));
        }

        try {
            $result = self::dispatch($channel, $args, $body, $user);
            return array(200, array('ok' => true, 'result' => $result));
        } catch (RpcError $e) {
            return array(200, array('ok' => true, 'result' => array(
                'success' => false, 'message' => $e->getMessage(),
            )));
        } catch (Throwable $e) {
            // Log the detail for the site owner; never send SQL errors to the browser.
            error_log('PodVet RPC '.$channel.': '.$e->getMessage());
            return array(500, array('ok' => true, 'result' => array(
                'success' => false, 'message' => 'Something went wrong while saving. Please try again.',
            )));
        }
    }

    private static function dispatch($channel, array $args, array $body, $user)
    {
        $first = isset($args[0]) ? $args[0] : null;
        $second = isset($args[1]) ? $args[1] : null;

        if ($user !== null) {
            $handled = ClinicRpc::handle($channel, $args, $body, $user);
            if ($handled !== ClinicRpc::SKIP) {
                return $handled;
            }
        }

        switch ($channel) {
            case 'login':
                return self::login($args);
            case 'clinic-signup':
                return self::signup($args);
            case 'forgot-password':
            case 'reset-password':
                return array('success' => false, 'message' =>
                    'Password reset by email is not set up on this server yet. Ask your clinic owner to set a new password for you in Employees > Users.');
            case 'get-session':
            case 'resume-session':
                return $user;
            case 'logout':
                return self::logout($body);
            case 'change-password':
                return self::changePassword($args, $user);
            case 'update-profile':
                return self::updateProfile($args, $user);
            case 'get-my-clinic':
                return array('success' => true, 'data' => Db::one('SELECT * FROM clinics WHERE id = ?', array($user['clinic_id'])));
            case 'get-time-format':
                return array('success' => true, 'use12Hour' => self::setting($user, 'use12Hour', '0') === '1');
            case 'set-time-format':
                $v = is_array($first) ? !empty($first['use12Hour']) : !empty($first);
                self::saveSetting($user, 'use12Hour', $v ? '1' : '0');
                return array('success' => true, 'use12Hour' => $v);
            case 'get-discount-range':
                return array('success' => true,
                    'min' => (float) self::setting($user, 'discount_min', '0'),
                    'max' => (float) self::setting($user, 'discount_max', '50'));
            case 'set-discount-range':
                self::requirePrivileged($user);
                $p = is_array($first) ? $first : array();
                self::saveSetting($user, 'discount_min', (string) (float) (isset($p['min']) ? $p['min'] : 0));
                self::saveSetting($user, 'discount_max', (string) (float) (isset($p['max']) ? $p['max'] : 50));
                return array('success' => true, 'message' => 'Discount range saved');
            case 'get-first-time-fee':
                return array('success' => true, 'fee' => (float) self::setting($user, 'first_time_fee', '0'));
            case 'set-first-time-fee':
                self::requirePrivileged($user);
                $fee = is_array($first) ? (isset($first['fee']) ? $first['fee'] : 0) : $first;
                self::saveSetting($user, 'first_time_fee', (string) (float) $fee);
                return array('success' => true, 'message' => 'Fee saved');
            case 'list-plans':
                return array();
            case 'get-branding-settings':
            case 'branding-get':
                return self::branding($user);
            case 'set-branding-settings':
            case 'branding-update':
                return self::saveBranding($args, $user);
            case 'patients-get-species':
                return array('success' => true, 'data' => Db::all(
                    'SELECT DISTINCT species FROM pets WHERE clinic_id = ? AND species IS NOT NULL ORDER BY species',
                    array($user['clinic_id'])
                ));
            case 'get-veterinarians':
                // The dashboard reads .data and the appointment screen reads .veterinarians.
                $vets = self::enrich(Db::all(
                    'SELECT * FROM employees WHERE clinic_id = ? ORDER BY name', array($user['clinic_id'])
                ), 'employee_id');
                return array('success' => true, 'data' => $vets, 'veterinarians' => $vets);
            case 'retrieve-users':
                return self::listUsers($first, $second, $user);
            case 'create-user':
                return self::createUser($first, $user);
            case 'update-user':
                return self::updateUser($first, $user);
            case 'delete-user':
                return self::deleteUser($first, $user);
            case 'create-client-and-pet':
                return self::createClientAndPet($first, $user);
            case 'check-duplicate-phone-number':
                return self::duplicatePhone($first, $second, $user);
            case 'patients-get-list':
                return self::patientList(is_array($first) ? $first : array(), $user);
            case 'records-search-pets':
                $q = is_array($first) ? (isset($first['query']) ? $first['query'] : '') : (string) $first;
                return self::patientList(array('search' => $q, 'limit' => 20), $user);
            case 'records-get-stats':
                return self::recordStats($user);
            case 'records-get-recent':
                return self::recentRecords(is_array($first) ? $first : array(), $user);
            case 'update-appointment-status':
                self::requireRow('appointments', $first, $user);
                Db::run('UPDATE appointments SET status = ? WHERE id = ? AND clinic_id = ?', array((string) $second, $first, $user['clinic_id']));
                return array('success' => true, 'message' => 'Status updated');
            case 'get-appointment-prediscount':
            case 'save-appointment-prediscount':
            case 'remove-appointment-prediscount':
                return self::prediscount($channel, $first, $user);
            case 'dismiss-reminder':
            case 'mark-reminder-notification-read':
                $id = is_array($first) ? (isset($first['id']) ? $first['id'] : null) : $first;
                Db::run('UPDATE reminders SET is_dismissed = 1 WHERE id = ? AND clinic_id = ?', array($id, $user['clinic_id']));
                return array('success' => true);
            case 'get-reminder-notifications':
                return array('success' => true, 'data' => Db::all(
                    'SELECT * FROM reminders WHERE clinic_id = ? AND (is_dismissed IS NULL OR is_dismissed = 0)
                     AND COALESCE(remind_on, due_date) <= ? ORDER BY COALESCE(remind_on, due_date) DESC LIMIT 100',
                    array($user['clinic_id'], date('Y-m-d'))
                ));
            case 'list-reminders-by-entity':
            case 'get-reminder-by-entity':
            case 'delete-reminder':
                return self::remindersByEntity($channel, $first, $user);
            case 'get-expense-total':
                $row = Db::one('SELECT COALESCE(SUM(amount), 0) AS total FROM expenses WHERE clinic_id = ?', array($user['clinic_id']));
                return array('success' => true, 'total' => (float) $row['total'], 'data' => array('total' => (float) $row['total']));
            case 'get-form':
                return self::getForm($first, $user);
            case 'get-client-portal-account':
                $row = Db::one(
                    'SELECT id, client_id, email, full_name, phone, is_active, last_login_at, created_at
                     FROM client_accounts WHERE client_id = ? AND clinic_id = ?',
                    array($first, $user['clinic_id'])
                );
                return array('success' => true, 'data' => $row, 'account' => $row);
            case 'create-client-portal-account':
                return self::createPortalAccount($first, $second, isset($args[2]) ? $args[2] : null, $user);
            case 'boarding-get-active-stays':
                return self::listResponse('boarding_stays', self::enrich(Db::all(
                    'SELECT * FROM boarding_stays WHERE clinic_id = ? AND date_out IS NULL ORDER BY id DESC',
                    array($user['clinic_id'])
                )), 'stays');
            case 'boarding-discontinue-medication':
                $id = is_array($first) ? (isset($first['id']) ? $first['id'] : null) : $first;
                Db::run('UPDATE boarding_medications SET is_active = 0, discontinued_at = ? WHERE id = ? AND clinic_id = ?',
                    array(date('Y-m-d H:i:s'), $id, $user['clinic_id']));
                return array('success' => true);
            case 'boarding-get-settings':
                $row = Db::one('SELECT * FROM boarding_settings WHERE clinic_id = ? ORDER BY id LIMIT 1', array($user['clinic_id']));
                return array('success' => true, 'data' => $row ?: array('feeding_interval_minutes' => 240, 'monitoring_interval_minutes' => 60));
            case 'boarding-update-settings':
                self::requirePrivileged($user);
                $p = self::cleanData('boarding_settings', is_array($first) ? $first : array());
                $row = Db::one('SELECT id FROM boarding_settings WHERE clinic_id = ? ORDER BY id LIMIT 1', array($user['clinic_id']));
                if ($row === null) {
                    $p['clinic_id'] = $user['clinic_id'];
                    Db::insert('boarding_settings', $p);
                } else {
                    Db::update('boarding_settings', $p, 'id = :id', array('id' => $row['id']));
                }
                return array('success' => true, 'message' => 'Settings saved');
            case 'get-upcoming-birthdays':
                return self::upcomingBirthdays($user);
            case 'is-lab-print-enabled':
                return array('success' => true, 'enabled' => false);
            case 'get-reports-data':
                return self::reportsData(is_array($first) ? $first : array(), $user);
            case 'get-payments-list':
                return self::paymentsList(is_array($first) ? $first : array(), $user);
            case 'get-client-unpaid-summary':
            case 'get-quick-bill-unpaid-clients':
            case 'get-product-billing-unpaid-clients':
                return self::unpaidClients(is_array($first) ? $first : array(), $user);
            case 'boarding-get-cage-units-with-status':
                $units = Db::all(
                    'SELECT u.*, t.type_name, s.id AS stay_id, s.pet_id, s.client_id
                     FROM cage_units u
                     LEFT JOIN cage_types t ON t.id = u.cage_type_id
                     LEFT JOIN boarding_stays s ON s.cage_unit_id = u.id AND s.date_out IS NULL AND s.clinic_id = u.clinic_id
                     WHERE u.clinic_id = ? ORDER BY u.cage_type_id, u.unit_label',
                    array($user['clinic_id'])
                );
                foreach ($units as &$u) {
                    $u['is_occupied'] = $u['stay_id'] !== null;
                    $u['status'] = $u['stay_id'] !== null ? 'occupied' : 'free';
                }
                unset($u);
                return array('success' => true, 'units' => self::enrich($units), 'data' => $units);
        }

        if (array_key_exists($channel, self::ROUTES)) {
            $route = self::ROUTES[$channel];
            return self::generic($route[0], $route[1], isset($route[2]) ? $route[2] : array(), $first, $second, $args, $user);
        }

        return array('success' => false, 'message' => 'This feature is not available on this server yet ('.$channel.').');
    }

    // ---------------------------------------------------------------- auth

    private static function authenticate(array $body)
    {
        $token = isset($body['session']['tokens']['accessToken']) ? $body['session']['tokens']['accessToken'] : null;
        return self::userForToken($token);
    }

    /** The signed-in user for an access token, or null. */
    public static function userForToken($token)
    {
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

    public static function localUser(array $row)
    {
        $clinicId = isset($row['clinic_id']) ? $row['clinic_id'] : 1;
        $clinic = Db::one('SELECT * FROM clinics WHERE id = ?', array($clinicId));
        if ($clinic === null) {
            $clinic = array();
        }
        $settings = self::settingsRow($clinicId);
        $role = isset($row['role']) ? strtoupper((string) $row['role']) : 'USER';
        return array(
            'id' => $row['id'],
            'name' => $row['name'],
            'username' => $row['username'],
            'email' => $row['email'],
            'isPlatformAdmin' => false,
            'organization_name' => isset($clinic['clinic_name']) ? $clinic['clinic_name'] : null,
            'clinic_id' => $clinicId,
            'clinic_slug' => isset($clinic['slug']) ? $clinic['slug'] : null,
            'role' => in_array($role, self::PRIVILEGED, true) ? 'admin' : 'user',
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

    private static function clientIp()
    {
        return isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : 'cli';
    }

    /** 10 failed logins per IP and identifier in 15 minutes, then a pause. */
    private static function checkLoginThrottle($identifier)
    {
        Db::pdo()->exec('CREATE TABLE IF NOT EXISTS pv_login_failures (ip VARCHAR(64), identifier VARCHAR(255), failed_at VARCHAR(32))');
        $since = date('Y-m-d H:i:s', time() - 15 * 60);
        Db::run('DELETE FROM pv_login_failures WHERE failed_at < ?', array($since));
        $row = Db::one(
            'SELECT COUNT(*) AS n FROM pv_login_failures WHERE ip = ? AND identifier = ? AND failed_at >= ?',
            array(self::clientIp(), strtolower($identifier), $since)
        );
        if ((int) $row['n'] >= 10) {
            throw new RpcError('Too many failed sign-in attempts. Please wait 15 minutes and try again.');
        }
    }

    private static function issueTokens($userId)
    {
        $access = bin2hex(random_bytes(32));
        $refresh = bin2hex(random_bytes(32));
        // Keep other devices signed in; only clear this user's expired tokens.
        Db::run('DELETE FROM auth_tokens WHERE user_id = ? AND expires_at <= ?', array($userId, date('Y-m-d H:i:s')));
        Db::insert('auth_tokens', array(
            'user_id' => $userId, 'token' => $access,
            'refresh_token' => $refresh, 'expires_at' => date('Y-m-d H:i:s', time() + 30 * 86400),
        ));
        return array('accessToken' => $access, 'refreshToken' => $refresh);
    }

    private static function login(array $args)
    {
        $payload = isset($args[0]) && is_array($args[0]) ? $args[0] : array();
        $identifier = trim((string) (isset($payload['identifier']) ? $payload['identifier'] : (isset($payload['username']) ? $payload['username'] : '')));
        $password = (string) (isset($payload['password']) ? $payload['password'] : '');
        if ($identifier === '' || $password === '') {
            return array('success' => false, 'message' => 'Enter your username and password.');
        }
        self::checkLoginThrottle($identifier);
        $row = Db::one('SELECT * FROM users WHERE username = ? OR email = ? ORDER BY id LIMIT 1', array($identifier, $identifier));

        if ($row === null || !password_verify($password, $row['password'])) {
            Db::run('INSERT INTO pv_login_failures (ip, identifier, failed_at) VALUES (?, ?, ?)',
                array(self::clientIp(), strtolower($identifier), date('Y-m-d H:i:s')));
            return array('success' => false, 'message' => 'Invalid username or password');
        }
        Db::run('DELETE FROM pv_login_failures WHERE ip = ? AND identifier = ?', array(self::clientIp(), strtolower($identifier)));

        return array(
            'success' => true,
            'message' => 'Login successful',
            'user' => self::localUser($row),
            'tokens' => self::issueTokens($row['id']),
        );
    }

    private static function validatePassword($password)
    {
        if (!is_string($password) || strlen($password) < self::MIN_PASSWORD) {
            throw new RpcError('Password must be at least '.self::MIN_PASSWORD.' characters.');
        }
    }

    private static function signup(array $args)
    {
        $p = isset($args[0]) && is_array($args[0]) ? $args[0] : array();
        // The sign-up screen sends the person under "owner" and the clinic fields at the top.
        if (isset($p['owner']) && is_array($p['owner'])) {
            $p = array_merge($p, $p['owner']);
            if (!isset($p['clinicAddress']) && isset($p['address'])) {
                $p['clinicAddress'] = $p['address'];
            }
            if (!isset($p['clinicPhone']) && isset($p['phone'])) {
                $p['clinicPhone'] = $p['phone'];
            }
        }
        if (isset($p['logoDataUrl']) && is_string($p['logoDataUrl'])
            && preg_match('#^data:image/(png|jpe?g|webp|gif);base64,#', $p['logoDataUrl'])
            && strlen($p['logoDataUrl']) < 1500000) {
            $p['logo'] = $p['logoDataUrl'];
        }
        $clinicName = trim((string) (isset($p['clinicName']) ? $p['clinicName'] : (isset($p['clinic_name']) ? $p['clinic_name'] : '')));
        $personName = trim((string) (isset($p['name']) ? $p['name'] : ''));
        if ($clinicName === '') {
            $clinicName = $personName !== '' ? $personName : 'My Clinic';
        }
        if ($personName === '') {
            $personName = $clinicName;
        }
        $email = trim((string) (isset($p['email']) ? $p['email'] : ''));
        $username = trim((string) (isset($p['username']) ? $p['username'] : $email));
        $password = isset($p['password']) ? $p['password'] : '';
        if ($username === '') {
            return array('success' => false, 'message' => 'Username is required');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return array('success' => false, 'message' => 'Enter a valid email address');
        }
        self::validatePassword($password);
        if ($email === '') {
            $email = $username;
        }
        if (Db::one('SELECT id FROM users WHERE username IN (?, ?) OR email IN (?, ?)', array($username, $email, $username, $email))) {
            return array('success' => false, 'message' => 'An account with this username or email already exists');
        }

        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $slug = trim(substr(preg_replace('/[^a-z0-9]+/', '-', strtolower($clinicName)), 0, 70), '-');
            $clinicId = Db::insert('clinics', array('clinic_name' => $clinicName, 'slug' => $slug));
            Db::run('UPDATE clinics SET slug = ? WHERE id = ?', array(($slug !== '' ? $slug : 'clinic').'-'.$clinicId, $clinicId));
            Db::insert('clinic_settings', array(
                'clinic_id' => $clinicId, 'clinic_name' => $clinicName,
                'address' => isset($p['clinicAddress']) ? $p['clinicAddress'] : null,
                'phone' => isset($p['clinicPhone']) ? $p['clinicPhone'] : null,
                'logo_url' => isset($p['logo']) && is_string($p['logo']) ? $p['logo'] : null,
            ));
            $userId = Db::insert('users', array(
                'name' => $personName, 'username' => $username, 'email' => $email,
                'phone_number' => isset($p['phoneNumber']) ? $p['phoneNumber'] : null,
                'password' => password_hash($password, PASSWORD_DEFAULT), 'role' => 'OWNER', 'clinic_id' => $clinicId,
            ));
            $tokens = self::issueTokens($userId);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $row = Db::one('SELECT * FROM users WHERE id = ?', array($userId));
        return array(
            'success' => true, 'message' => 'Clinic created successfully',
            'user' => self::localUser($row),
            'tokens' => $tokens,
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
        $p = isset($args[0]) && is_array($args[0]) ? $args[0] : array();
        $row = Db::one('SELECT * FROM users WHERE id = ?', array($user['id']));
        $current = isset($p['currentPassword']) ? (string) $p['currentPassword'] : '';
        if ($row === null || !password_verify($current, $row['password'])) {
            return array('success' => false, 'message' => 'Current password is incorrect');
        }
        $new = isset($p['newPassword']) ? $p['newPassword'] : '';
        self::validatePassword($new);
        Db::run('UPDATE users SET password = ? WHERE id = ?', array(password_hash($new, PASSWORD_DEFAULT), $user['id']));
        return array('success' => true, 'message' => 'Password changed successfully');
    }

    private static function updateProfile(array $args, array $user)
    {
        $p = isset($args[0]) && is_array($args[0]) ? $args[0] : array();
        $data = array();
        if (isset($p['name']) && trim((string) $p['name']) !== '') {
            $data['name'] = trim((string) $p['name']);
        }
        if (isset($p['username']) && trim((string) $p['username']) !== '') {
            $username = trim((string) $p['username']);
            if (Db::one('SELECT id FROM users WHERE (username = ? OR email = ?) AND id <> ?', array($username, $username, $user['id']))) {
                return array('success' => false, 'message' => 'That username is already taken');
            }
            $data['username'] = $username;
        }
        Db::update('users', $data, 'id = :id', array('id' => $user['id']));
        $row = Db::one('SELECT * FROM users WHERE id = ?', array($user['id']));
        return array('success' => true, 'message' => 'Profile updated successfully', 'user' => self::localUser($row));
    }

    public static function isPrivileged(array $user)
    {
        return in_array($user['membership_role'], self::PRIVILEGED, true);
    }

    public static function requirePrivileged(array $user)
    {
        if (!self::isPrivileged($user)) {
            throw new RpcError('Only the clinic owner or an admin can do this.');
        }
    }

    // ---------------------------------------------------------------- users

    const USER_COLUMNS = 'id, name, username, email, role, phone_number, clinic_id, created_at';

    private static function listUsers($page, $query, array $user)
    {
        $where = 'clinic_id = :cid';
        $params = array('cid' => $user['clinic_id']);
        if (is_string($query) && trim($query) !== '') {
            $where .= ' AND (name LIKE :q OR username LIKE :q2 OR email LIKE :q3)';
            $params['q'] = $params['q2'] = $params['q3'] = '%'.trim($query).'%';
        }
        list($page, $limit) = self::paging(is_numeric($page) ? array('page' => $page) : $page);
        $total = (int) Db::one('SELECT COUNT(*) AS n FROM users WHERE '.$where, $params)['n'];
        $rows = Db::all('SELECT '.self::USER_COLUMNS.' FROM users WHERE '.$where.' ORDER BY id LIMIT '.$limit.' OFFSET '.(($page - 1) * $limit), $params);
        foreach ($rows as &$r) {
            $r['user_id'] = $r['id'];
            $r['role'] = strtolower((string) $r['role']);
        }
        unset($r);
        return array('success' => true, 'data' => $rows, 'users' => $rows, 'total' => $total,
            'page' => $page, 'totalPages' => max(1, (int) ceil($total / $limit)));
    }

    private static function normaliseRole($role, array $actor)
    {
        $role = strtoupper(trim((string) $role));
        $allowed = array('ADMIN', 'USER', 'DOCTOR', 'RECEPTIONIST', 'STAFF');
        if ($actor['membership_role'] === 'OWNER') {
            $allowed[] = 'OWNER';
        }
        if (!in_array($role, $allowed, true)) {
            throw new RpcError('That role is not allowed.');
        }
        return $role;
    }

    private static function createUser($p, array $user)
    {
        self::requirePrivileged($user);
        $p = is_array($p) ? $p : array();
        $username = trim((string) (isset($p['username']) ? $p['username'] : ''));
        $email = trim((string) (isset($p['email']) ? $p['email'] : ''));
        if ($username === '' || $email === '') {
            return array('success' => false, 'message' => 'Username and email are required');
        }
        self::validatePassword(isset($p['password']) ? $p['password'] : '');
        if (Db::one('SELECT id FROM users WHERE username IN (?, ?) OR email IN (?, ?)', array($username, $email, $username, $email))) {
            return array('success' => false, 'message' => 'An account with this username or email already exists');
        }
        $id = Db::insert('users', array(
            'name' => trim((string) (isset($p['name']) ? $p['name'] : $username)),
            'username' => $username, 'email' => $email,
            'phone_number' => isset($p['phone_number']) ? $p['phone_number'] : null,
            'password' => password_hash($p['password'], PASSWORD_DEFAULT),
            'role' => self::normaliseRole(isset($p['role']) && $p['role'] !== '' ? $p['role'] : 'USER', $user),
            'clinic_id' => $user['clinic_id'],
        ));
        return array('success' => true, 'message' => 'User created successfully', 'id' => $id);
    }

    private static function updateUser($p, array $user)
    {
        $p = is_array($p) ? $p : array();
        $id = isset($p['id']) ? (int) $p['id'] : 0;
        $self = $id === (int) $user['id'];
        if (!$self) {
            self::requirePrivileged($user);
        }
        $target = Db::one('SELECT * FROM users WHERE id = ? AND clinic_id = ?', array($id, $user['clinic_id']));
        if ($target === null) {
            return array('success' => false, 'message' => 'User not found');
        }
        if (strtoupper((string) $target['role']) === 'OWNER' && !$self && $user['membership_role'] !== 'OWNER') {
            throw new RpcError('Only the owner can change the owner account.');
        }
        $data = array();
        foreach (array('name', 'phone_number') as $k) {
            if (isset($p[$k])) {
                $data[$k] = $p[$k];
            }
        }
        foreach (array('username', 'email') as $k) {
            if (isset($p[$k]) && trim((string) $p[$k]) !== '') {
                $v = trim((string) $p[$k]);
                if (Db::one('SELECT id FROM users WHERE (username = ? OR email = ?) AND id <> ?', array($v, $v, $id))) {
                    return array('success' => false, 'message' => 'That '.$k.' is already taken');
                }
                $data[$k] = $v;
            }
        }
        if (isset($p['password']) && $p['password'] !== '') {
            self::validatePassword($p['password']);
            $data['password'] = password_hash($p['password'], PASSWORD_DEFAULT);
        }
        if (isset($p['role']) && $p['role'] !== '' && !$self) {
            $data['role'] = self::normaliseRole($p['role'], $user);
        }
        Db::update('users', $data, 'id = :id', array('id' => $id));
        if (isset($data['password']) && !$self) {
            Db::run('DELETE FROM auth_tokens WHERE user_id = ?', array($id));
        }
        return array('success' => true, 'message' => 'User updated successfully');
    }

    private static function deleteUser($id, array $user)
    {
        self::requirePrivileged($user);
        $id = (int) (is_array($id) ? (isset($id['id']) ? $id['id'] : 0) : $id);
        if ($id === (int) $user['id']) {
            return array('success' => false, 'message' => 'You cannot delete your own account');
        }
        $target = Db::one('SELECT * FROM users WHERE id = ? AND clinic_id = ?', array($id, $user['clinic_id']));
        if ($target === null) {
            return array('success' => false, 'message' => 'User not found');
        }
        if (strtoupper((string) $target['role']) === 'OWNER') {
            return array('success' => false, 'message' => 'The clinic owner cannot be deleted');
        }
        Db::run('DELETE FROM auth_tokens WHERE user_id = ?', array($id));
        Db::run('DELETE FROM users WHERE id = ?', array($id));
        return array('success' => true, 'message' => 'User deleted');
    }

    // ---------------------------------------------------------------- branding and settings

    public static function settingsRow($clinicId)
    {
        return Db::one('SELECT * FROM clinic_settings WHERE clinic_id = ? ORDER BY id LIMIT 1', array($clinicId));
    }

    /** Public branding for the landing page: clinic 1, safe fields only. */
    public static function publicBranding()
    {
        $s = self::settingsRow(1);
        if ($s === null) {
            return array();
        }
        return array_intersect_key($s, array_flip(array('clinic_name', 'brand_color', 'logo_url', 'address', 'phone', 'tagline', 'powered_by')));
    }

    private static function branding(array $user)
    {
        $s = self::settingsRow($user['clinic_id']);
        if ($s === null) {
            $s = array();
        }
        return array('success' => true, 'data' => $s, 'settings' => $s);
    }

    public static function saveBranding(array $args, array $user)
    {
        self::requirePrivileged($user);
        $p = isset($args[0]) && is_array($args[0]) ? $args[0] : array();
        $data = self::cleanData('clinic_settings', $p);
        $s = self::settingsRow($user['clinic_id']);
        if ($s === null) {
            $data['clinic_id'] = $user['clinic_id'];
            Db::insert('clinic_settings', $data);
        } else {
            Db::update('clinic_settings', $data, 'id = :id', array('id' => $s['id']));
        }
        if (isset($data['clinic_name']) && trim((string) $data['clinic_name']) !== '') {
            Db::run('UPDATE clinics SET clinic_name = ? WHERE id = ?', array($data['clinic_name'], $user['clinic_id']));
        }
        $row = Db::one('SELECT * FROM users WHERE id = ?', array($user['id']));
        return array('success' => true, 'message' => 'Branding updated', 'user' => self::localUser($row));
    }

    public static function setting(array $user, $key, $default)
    {
        $row = Db::one('SELECT meta_value FROM pv_meta WHERE meta_key = ?', array('clinic:'.$user['clinic_id'].':'.$key));
        return $row === null ? $default : $row['meta_value'];
    }

    public static function saveSetting(array $user, $key, $value)
    {
        $k = 'clinic:'.$user['clinic_id'].':'.$key;
        if (Db::one('SELECT meta_key FROM pv_meta WHERE meta_key = ?', array($k))) {
            Db::run('UPDATE pv_meta SET meta_value = ? WHERE meta_key = ?', array($value, $k));
        } else {
            Db::run('INSERT INTO pv_meta (meta_key, meta_value) VALUES (?, ?)', array($k, $value));
        }
    }

    // ---------------------------------------------------------------- generic CRUD

    /** Drop unknown and protected columns from client data. */
    public static function cleanData($table, array $data)
    {
        foreach (self::PROTECTED_COLUMNS as $c) {
            unset($data[$c]);
        }
        $allowed = Db::columns($table);
        $out = array();
        foreach ($data as $k => $v) {
            if (!in_array($k, $allowed, true)) {
                continue;
            }
            if (is_array($v) || is_object($v)) {
                $v = json_encode($v);
            } elseif (is_bool($v)) {
                $v = $v ? 1 : 0;
            }
            $out[$k] = $v;
        }
        return $out;
    }

    /** Refuse references to rows that belong to another clinic. */
    public static function checkReferences($table, array $data, array $user)
    {
        foreach (self::REFERENCES as $col => $refTable) {
            if (!array_key_exists($col, $data) || $data[$col] === null || $data[$col] === '' || $refTable === $table) {
                continue;
            }
            if (!Db::one('SELECT id FROM `'.$refTable.'` WHERE id = ? AND clinic_id = ?', array($data[$col], $user['clinic_id']))) {
                throw new RpcError('A linked record was not found.');
            }
        }
    }

    public static function requireRow($table, $id, array $user)
    {
        $row = Db::one('SELECT * FROM `'.$table.'` WHERE id = ? AND clinic_id = ?', array($id, $user['clinic_id']));
        if ($row === null) {
            throw new RpcError('Record not found.');
        }
        return $row;
    }

    /** @return array{0:int,1:int} page, limit */
    public static function paging($p)
    {
        $p = is_array($p) ? $p : array();
        $page = isset($p['page']) && (int) $p['page'] > 0 ? (int) $p['page'] : 1;
        $limit = 0;
        foreach (array('limit', 'pageSize', 'perPage', 'per_page') as $k) {
            if (isset($p[$k]) && (int) $p[$k] > 0) {
                $limit = (int) $p[$k];
            }
        }
        if ($limit === 0) {
            $limit = 25;
        }
        return array($page, min($limit, 1000));
    }

    public static function generic($op, $table, array $opts, $first, $second, array $args, array $user)
    {
        $cid = $user['clinic_id'];
        $alias = array_key_exists($table, self::ID_ALIASES) ? self::ID_ALIASES[$table] : null;

        if ($op === 'list') {
            $where = array('clinic_id = :cid');
            $params = array('cid' => $cid);
            if (isset($opts['set'])) {
                foreach ($opts['set'] as $k => $v) {
                    $where[] = '`'.$k.'` = :set_'.$k;
                    $params['set_'.$k] = $v;
                }
            }
            $query = '';
            $paging = array();
            if (isset($opts['by'])) {
                // First argument is the parent id (pet, client, vendor, ...).
                $parent = is_array($first) ? (isset($first[$opts['by']]) ? $first[$opts['by']] : (isset($first['id']) ? $first['id'] : null)) : $first;
                if ($parent === null || $parent === '') {
                    return self::listResponse($table, array(), isset($opts['key']) ? $opts['key'] : null);
                }
                $where[] = '`'.$opts['by'].'` = :parent';
                $params['parent'] = $parent;
                $paging = array('limit' => 1000);
            } elseif (is_array($first)) {
                // A params object: page/limit/search plus equality filters on real columns.
                $paging = $first;
                foreach (array('search', 'query', 'q', 'term') as $k) {
                    if (isset($first[$k]) && is_string($first[$k])) {
                        $query = $first[$k];
                    }
                }
                $cols = Db::columns($table);
                foreach ($first as $k => $v) {
                    if (in_array($k, $cols, true) && !in_array($k, array('clinic_id'), true) && is_scalar($v) && $v !== '') {
                        $where[] = '`'.$k.'` = :f_'.$k;
                        $params['f_'.$k] = $v;
                    }
                }
            } else {
                // (page, query) or (searchTerm[, category]).
                if (is_numeric($first)) {
                    $paging = array('page' => $first);
                    $query = is_string($second) ? $second : '';
                } elseif (is_string($first)) {
                    $query = $first;
                    $paging = array('limit' => 100);
                }
            }
            if (isset($opts['categoryArg']) && isset($args[$opts['categoryArg']]) && is_string($args[$opts['categoryArg']]) && $args[$opts['categoryArg']] !== '') {
                $where[] = 'category = :cat';
                $params['cat'] = $args[$opts['categoryArg']];
            }
            $query = trim((string) $query);
            if ($query !== '' && array_key_exists($table, self::SEARCH)) {
                $or = array();
                foreach (self::SEARCH[$table] as $i => $col) {
                    $or[] = '`'.$col.'` LIKE :q'.$i;
                    $params['q'.$i] = '%'.$query.'%';
                }
                $where[] = '('.implode(' OR ', $or).')';
            }
            list($page, $limit) = self::paging($paging);
            $sqlWhere = implode(' AND ', $where);
            $total = (int) Db::one('SELECT COUNT(*) AS n FROM `'.$table.'` WHERE '.$sqlWhere, $params)['n'];
            $rows = Db::all('SELECT * FROM `'.$table.'` WHERE '.$sqlWhere.' ORDER BY id DESC LIMIT '.$limit.' OFFSET '.(($page - 1) * $limit), $params);
            $rows = self::enrich($rows, $alias);
            $out = self::listResponse($table, $rows, isset($opts['key']) ? $opts['key'] : null);
            $out['total'] = $total;
            $out['page'] = $page;
            $out['totalPages'] = max(1, (int) ceil($total / $limit));
            if (!empty($opts['withPets'])) {
                $ids = array_column($rows, 'id');
                $out['pets'] = $ids ? self::enrich(Db::all(
                    'SELECT * FROM pets WHERE clinic_id = ? AND client_id IN ('.implode(',', array_fill(0, count($ids), '?')).')',
                    array_merge(array($cid), $ids)
                ), 'pet_id') : array();
            }
            return $out;
        }

        if ($op === 'one') {
            $by = isset($opts['by']) ? $opts['by'] : 'id';
            $value = is_array($first) ? (isset($first[$by]) ? $first[$by] : (isset($first['id']) ? $first['id'] : null)) : $first;
            $row = Db::one('SELECT * FROM `'.$table.'` WHERE `'.$by.'` = ? AND clinic_id = ? ORDER BY id DESC LIMIT 1', array($value, $cid));
            if ($row !== null) {
                $row = self::enrich(array($row), $alias)[0];
            }
            return array('success' => $row !== null, 'data' => $row, 'message' => $row === null ? 'Not found' : null);
        }

        if ($op === 'create') {
            $raw = is_array($first) ? $first : (is_array($second) ? $second : array());
            $data = self::cleanData($table, $raw);
            if (isset($opts['set'])) {
                $data = array_merge($data, $opts['set']);
            }
            self::checkReferences($table, $data, $user);
            $data['clinic_id'] = $cid;
            $pdo = Db::pdo();
            $pdo->beginTransaction();
            try {
                $id = Db::insert($table, $data);
                if (isset($opts['items'])) {
                    $itemTable = $opts['items'][0];
                    $fk = $opts['items'][1];
                    $listKey = isset($opts['items'][2]) ? $opts['items'][2] : 'items';
                    $items = isset($raw[$listKey]) && is_array($raw[$listKey]) ? $raw[$listKey] : array();
                    foreach ($items as $item) {
                        if (!is_array($item)) {
                            continue;
                        }
                        $row = self::cleanData($itemTable, $item);
                        self::checkReferences($itemTable, $row, $user);
                        $row[$fk] = $id;
                        $row['clinic_id'] = $cid;
                        Db::insert($itemTable, $row);
                    }
                }
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            $out = array('success' => true, 'message' => 'Saved successfully', 'id' => $id);
            if ($alias !== null) {
                $out[lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $alias))))] = $id;
            }
            return $out;
        }

        if ($op === 'update') {
            list($id, $data) = self::idAndData($first, $second, $alias);
            if ($id === null) {
                return array('success' => false, 'message' => 'Missing id');
            }
            self::requireRow($table, $id, $user);
            $data = self::cleanData($table, $data);
            if (isset($opts['set'])) {
                $data = array_merge($data, $opts['set']);
            }
            self::checkReferences($table, $data, $user);
            Db::update($table, $data, 'id = :id AND clinic_id = :cid', array('id' => $id, 'cid' => $cid));
            return array('success' => true, 'message' => 'Updated successfully');
        }

        if ($op === 'delete') {
            $id = is_array($first)
                ? (isset($first['id']) ? $first['id'] : ($alias !== null && isset($first[$alias]) ? $first[$alias] : null))
                : $first;
            if ($id === null || $id === '') {
                return array('success' => false, 'message' => 'Missing id');
            }
            $n = Db::delete($table, 'id = :id AND clinic_id = :cid', array('id' => $id, 'cid' => $cid));
            return $n > 0
                ? array('success' => true, 'message' => 'Deleted successfully')
                : array('success' => false, 'message' => 'Record not found');
        }

        return array('success' => false, 'message' => 'Unsupported operation');
    }

    public static function listResponse($table, array $rows, $key)
    {
        $out = array('success' => true, 'data' => $rows, 'total' => count($rows), 'page' => 1, 'totalPages' => 1);
        $out[$table] = $rows;
        if ($key !== null) {
            $out[$key] = $rows;
        }
        return $out;
    }

    private static function idAndData($first, $second, $alias)
    {
        if ((is_numeric($first) || is_string($first)) && is_array($second)) {
            return array($first, $second);
        }
        if (is_array($first)) {
            $id = isset($first['id']) ? $first['id'] : ($alias !== null && isset($first[$alias]) ? $first[$alias] : null);
            unset($first['id']);
            return array($id, $first);
        }
        return array(null, array());
    }

    /**
     * Add the "<entity>_id" alias the screens read, plus the client and pet
     * names for rows that reference them.
     */
    public static function enrich(array $rows, $alias = null)
    {
        if ($rows === array()) {
            return $rows;
        }
        $clientIds = array();
        $petIds = array();
        foreach ($rows as $r) {
            if (!empty($r['client_id'])) {
                $clientIds[$r['client_id']] = true;
            }
            if (!empty($r['pet_id'])) {
                $petIds[$r['pet_id']] = true;
            }
        }
        $clients = self::byId('clients', array_keys($clientIds));
        $pets = self::byId('pets', array_keys($petIds));
        foreach ($rows as &$r) {
            if ($alias !== null && !array_key_exists($alias, $r) && isset($r['id'])) {
                $r[$alias] = $r['id'];
            }
            if (!empty($r['client_id']) && isset($clients[$r['client_id']])) {
                $c = $clients[$r['client_id']];
                $r += array('client_name' => $c['client_name'], 'contact_number' => $c['contact_number']);
            }
            if (!empty($r['pet_id']) && isset($pets[$r['pet_id']])) {
                $pt = $pets[$r['pet_id']];
                $r += array('pet_name' => $pt['pet_name'], 'species' => $pt['species'], 'breed' => $pt['breed']);
            }
        }
        unset($r);
        return $rows;
    }

    public static function byId($table, array $ids)
    {
        if ($ids === array()) {
            return array();
        }
        $rows = Db::all('SELECT * FROM `'.$table.'` WHERE id IN ('.implode(',', array_fill(0, count($ids), '?')).')', $ids);
        $out = array();
        foreach ($rows as $r) {
            $out[$r['id']] = $r;
        }
        return $out;
    }

    // ---------------------------------------------------------------- specific channels

    private static function createClientAndPet($p, array $user)
    {
        $p = is_array($p) ? $p : array();
        $client = self::cleanData('clients', isset($p['client']) && is_array($p['client']) ? $p['client'] : array());
        $pet = self::cleanData('pets', isset($p['pet']) && is_array($p['pet']) ? $p['pet'] : array());
        if (empty($client['client_name'])) {
            return array('success' => false, 'message' => 'Client name is required');
        }
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $client['clinic_id'] = $user['clinic_id'];
            $clientId = Db::insert('clients', $client);
            $petId = null;
            if (!empty($pet['pet_name'])) {
                $pet['client_id'] = $clientId;
                $pet['clinic_id'] = $user['clinic_id'];
                $petId = Db::insert('pets', $pet);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return array('success' => true, 'message' => 'Client and pet created', 'clientId' => $clientId,
            'petId' => $petId, 'client_id' => $clientId, 'pet_id' => $petId);
    }

    private static function duplicatePhone($phone, $excludeId, array $user)
    {
        $phone = trim((string) $phone);
        if ($phone === '') {
            return array('success' => true, 'isDuplicate' => false, 'exists' => false);
        }
        $row = Db::one(
            'SELECT id, client_name, contact_number FROM clients WHERE clinic_id = ? AND contact_number = ? AND id <> ? LIMIT 1',
            array($user['clinic_id'], $phone, (int) $excludeId)
        );
        if ($row !== null) {
            $row['client_id'] = $row['id'];
        }
        return array('success' => true, 'isDuplicate' => $row !== null, 'exists' => $row !== null, 'duplicate' => $row !== null, 'client' => $row);
    }

    private static function patientList(array $p, array $user)
    {
        list($page, $limit) = self::paging($p);
        $where = 'p.clinic_id = :cid';
        $params = array('cid' => $user['clinic_id']);
        $q = '';
        foreach (array('search', 'query', 'q') as $k) {
            if (isset($p[$k]) && is_string($p[$k])) {
                $q = trim($p[$k]);
            }
        }
        if ($q !== '') {
            $where .= ' AND (p.pet_name LIKE :q1 OR p.species LIKE :q2 OR p.breed LIKE :q3 OR c.client_name LIKE :q4 OR c.contact_number LIKE :q5)';
            foreach (array('q1', 'q2', 'q3', 'q4', 'q5') as $k) {
                $params[$k] = '%'.$q.'%';
            }
        }
        if (!empty($p['species']) && is_string($p['species'])) {
            $where .= ' AND p.species = :sp';
            $params['sp'] = $p['species'];
        }
        $from = 'FROM pets p LEFT JOIN clients c ON c.id = p.client_id AND c.clinic_id = p.clinic_id WHERE '.$where;
        $total = (int) Db::one('SELECT COUNT(*) AS n '.$from, $params)['n'];
        $rows = Db::all(
            'SELECT p.*, p.id AS pet_id, c.client_name, c.contact_number, c.address AS client_address '
            .$from.' ORDER BY p.id DESC LIMIT '.$limit.' OFFSET '.(($page - 1) * $limit),
            $params
        );
        return array('success' => true, 'data' => $rows, 'pets' => $rows, 'total' => $total,
            'page' => $page, 'totalPages' => max(1, (int) ceil($total / $limit)));
    }

    private static function recordStats(array $user)
    {
        $cid = $user['clinic_id'];
        $count = function ($table) use ($cid) {
            return (int) Db::one('SELECT COUNT(*) AS n FROM `'.$table.'` WHERE clinic_id = ?', array($cid))['n'];
        };
        return array('success' => true, 'data' => array(
            'totalPets' => $count('pets'), 'totalClients' => $count('clients'),
            'soapNotes' => $count('soap_notes'), 'vaccinations' => $count('vaccinations'),
            'prescriptions' => $count('prescriptions'), 'labResults' => $count('lab_test_results'),
        ));
    }

    private static function recentRecords(array $p, array $user)
    {
        list($page, $limit) = self::paging($p + array('limit' => 20));
        $rows = Db::all('SELECT * FROM soap_notes WHERE clinic_id = ? ORDER BY id DESC LIMIT '.$limit.' OFFSET '.(($page - 1) * $limit),
            array($user['clinic_id']));
        return array('success' => true, 'data' => self::enrich($rows, 'soap_note_id'));
    }

    private static function prediscount($channel, $p, array $user)
    {
        $p = is_array($p) ? $p : array('appointmentId' => $p);
        $id = isset($p['appointmentId']) ? $p['appointmentId'] : (isset($p['appointment_id']) ? $p['appointment_id'] : (isset($p['id']) ? $p['id'] : null));
        $appt = self::requireRow('appointments', $id, $user);
        if ($channel === 'get-appointment-prediscount') {
            return array('success' => true, 'data' => array(
                'type' => $appt['prediscount_type'], 'value' => $appt['prediscount_value'],
            ));
        }
        if ($channel === 'remove-appointment-prediscount') {
            Db::run('UPDATE appointments SET prediscount_type = NULL, prediscount_value = NULL WHERE id = ?', array($appt['id']));
            return array('success' => true, 'message' => 'Discount removed');
        }
        $type = isset($p['type']) ? $p['type'] : (isset($p['prediscount_type']) ? $p['prediscount_type'] : (isset($p['discountType']) ? $p['discountType'] : null));
        $value = isset($p['value']) ? $p['value'] : (isset($p['prediscount_value']) ? $p['prediscount_value'] : (isset($p['discountValue']) ? $p['discountValue'] : null));
        Db::run('UPDATE appointments SET prediscount_type = ?, prediscount_value = ? WHERE id = ?', array($type, $value, $appt['id']));
        return array('success' => true, 'message' => 'Discount saved');
    }

    private static function remindersByEntity($channel, $p, array $user)
    {
        $p = is_array($p) ? $p : array();
        $type = isset($p['entity_type']) ? $p['entity_type'] : null;
        $entity = isset($p['entity_id']) ? $p['entity_id'] : null;
        $params = array($user['clinic_id'], $type, $entity);
        if ($channel === 'delete-reminder') {
            Db::run('DELETE FROM reminders WHERE clinic_id = ? AND entity_type = ? AND entity_id = ?', $params);
            return array('success' => true, 'message' => 'Reminder deleted');
        }
        $rows = Db::all('SELECT * FROM reminders WHERE clinic_id = ? AND entity_type = ? AND entity_id = ? ORDER BY id DESC', $params);
        $rows = self::enrich($rows, 'reminder_id');
        if ($channel === 'get-reminder-by-entity') {
            $row = $rows ? $rows[0] : null;
            return array('success' => true, 'data' => $row, 'reminder' => $row);
        }
        return array('success' => true, 'data' => $rows, 'reminders' => $rows);
    }

    private static function getForm($id, array $user)
    {
        $id = is_array($id) ? (isset($id['id']) ? $id['id'] : null) : $id;
        $form = Db::one('SELECT * FROM forms WHERE id = ? AND clinic_id = ?', array($id, $user['clinic_id']));
        if ($form === null) {
            return array('success' => false, 'message' => 'Form not found');
        }
        $pages = Db::all('SELECT * FROM form_pages WHERE form_id = ? ORDER BY page_index', array($id));
        foreach ($pages as &$pg) {
            $decoded = json_decode((string) $pg['fields'], true);
            $pg['fields'] = is_array($decoded) ? $decoded : array();
        }
        unset($pg);
        $form['pages'] = $pages;
        $form['form_id'] = $form['id'];
        return array('success' => true, 'data' => $form, 'form' => $form);
    }

    private static function createPortalAccount($clientId, $email, $password, array $user)
    {
        $client = self::requireRow('clients', $clientId, $user);
        $email = trim((string) $email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return array('success' => false, 'message' => 'Enter a valid email address');
        }
        self::validatePassword($password);
        $existing = Db::one('SELECT id FROM client_accounts WHERE client_id = ? AND clinic_id = ?', array($client['id'], $user['clinic_id']));
        $data = array('email' => $email, 'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'full_name' => $client['client_name'], 'phone' => $client['contact_number'], 'is_active' => 1);
        if ($existing) {
            Db::update('client_accounts', $data, 'id = :id', array('id' => $existing['id']));
        } else {
            $data['client_id'] = $client['id'];
            $data['clinic_id'] = $user['clinic_id'];
            Db::insert('client_accounts', $data);
        }
        return array('success' => true, 'message' => 'Portal account saved');
    }

    private static function dateRange(array $p)
    {
        $start = isset($p['startDate']) && is_string($p['startDate']) && $p['startDate'] !== '' ? substr($p['startDate'], 0, 10) : '0000-01-01';
        $end = isset($p['endDate']) && is_string($p['endDate']) && $p['endDate'] !== '' ? substr($p['endDate'], 0, 10) : '9999-12-31';
        return array($start, $end.' 23:59:59');
    }

    private static function reportsData(array $p, array $user)
    {
        $cid = $user['clinic_id'];
        list($start, $end) = self::dateRange($p);
        $one = function ($sql, $params) {
            $row = Db::one($sql, $params);
            return $row === null ? 0 : (float) array_values($row)[0];
        };
        $billingRevenue = $one('SELECT COALESCE(SUM(amount_paid), 0) FROM billing WHERE clinic_id = ? AND created_at BETWEEN ? AND ?', array($cid, $start, $end));
        $grossBilling = $one('SELECT COALESCE(SUM(final_total), 0) FROM billing WHERE clinic_id = ? AND created_at BETWEEN ? AND ?', array($cid, $start, $end));
        $expenses = $one('SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE clinic_id = ? AND COALESCE(date, created_at) BETWEEN ? AND ?', array($cid, $start, $end));
        $monthly = Db::all(
            "SELECT substr(created_at, 1, 7) AS month, COALESCE(SUM(amount_paid), 0) AS revenue
             FROM billing WHERE clinic_id = ? AND created_at BETWEEN ? AND ? GROUP BY substr(created_at, 1, 7) ORDER BY month",
            array($cid, $start, $end)
        );
        return array('success' => true, 'data' => array(
            'totalRevenue' => $billingRevenue - $expenses,
            'grossRevenue' => $grossBilling,
            'billingRevenue' => $billingRevenue,
            'appointmentRevenue' => 0,
            'totalExpenses' => $expenses,
            'totalBilling' => $one('SELECT COUNT(*) FROM billing WHERE clinic_id = ? AND created_at BETWEEN ? AND ?', array($cid, $start, $end)),
            'totalAppointments' => $one('SELECT COUNT(*) FROM appointments WHERE clinic_id = ? AND COALESCE(appointment_date, created_at) BETWEEN ? AND ?', array($cid, $start, $end)),
            'totalClients' => $one('SELECT COUNT(*) FROM clients WHERE clinic_id = ?', array($cid)),
            'totalPets' => $one('SELECT COUNT(*) FROM pets WHERE clinic_id = ?', array($cid)),
            'monthlyRevenue' => $monthly,
            'topServices' => array(),
            'clientGrowth' => array(),
        ));
    }

    private static function paymentsList(array $p, array $user)
    {
        list($page, $limit) = self::paging($p);
        $where = 'clinic_id = :cid';
        $params = array('cid' => $user['clinic_id']);
        if (!empty($p['statusFilter']) && is_string($p['statusFilter']) && strtolower($p['statusFilter']) !== 'all') {
            $where .= ' AND LOWER(status) = :st';
            $params['st'] = strtolower($p['statusFilter']);
        }
        if (!empty($p['search']) && is_string($p['search'])) {
            $where .= ' AND (customer_name LIKE :q1 OR customer_phone LIKE :q2 OR invoice_no LIKE :q3)';
            $params['q1'] = $params['q2'] = $params['q3'] = '%'.trim($p['search']).'%';
        }
        $total = (int) Db::one('SELECT COUNT(*) AS n FROM billing WHERE '.$where, $params)['n'];
        $rows = self::enrich(Db::all('SELECT * FROM billing WHERE '.$where.' ORDER BY id DESC LIMIT '.$limit.' OFFSET '.(($page - 1) * $limit), $params), 'billing_id');
        return array('success' => true, 'payments' => $rows, 'data' => $rows, 'total' => $total,
            'page' => $page, 'totalPages' => max(1, (int) ceil($total / $limit)));
    }

    private static function unpaidClients(array $p, array $user)
    {
        list($page, $limit) = self::paging($p);
        $params = array('cid' => $user['clinic_id']);
        $search = '';
        if (!empty($p['search']) && is_string($p['search'])) {
            $search = ' AND (c.client_name LIKE :q1 OR c.contact_number LIKE :q2)';
            $params['q1'] = $params['q2'] = '%'.trim($p['search']).'%';
        }
        $base = 'FROM billing b JOIN clients c ON c.id = b.client_id AND c.clinic_id = b.clinic_id
                 WHERE b.clinic_id = :cid AND COALESCE(b.final_total, 0) > COALESCE(b.amount_paid, 0)'.$search;
        $total = (int) Db::one('SELECT COUNT(DISTINCT c.id) AS n '.$base, $params)['n'];
        $rows = Db::all(
            'SELECT c.id AS client_id, c.client_name, c.contact_number, COUNT(b.id) AS unpaid_count,
                    SUM(COALESCE(b.final_total, 0) - COALESCE(b.amount_paid, 0)) AS total_due '
            .$base.' GROUP BY c.id, c.client_name, c.contact_number ORDER BY total_due DESC LIMIT '.$limit.' OFFSET '.(($page - 1) * $limit),
            $params
        );
        return array('success' => true, 'clients' => $rows, 'data' => $rows, 'total' => $total,
            'page' => $page, 'totalPages' => max(1, (int) ceil($total / $limit)));
    }

    private static function upcomingBirthdays(array $user)
    {
        $rows = Db::all(
            "SELECT * FROM pets WHERE clinic_id = ? AND date_of_birth IS NOT NULL AND date_of_birth <> ''",
            array($user['clinic_id'])
        );
        $today = strtotime(date('Y-m-d'));
        $out = array();
        foreach ($rows as $r) {
            $dob = strtotime((string) $r['date_of_birth']);
            if ($dob === false) {
                continue;
            }
            $next = strtotime(date('Y', $today).'-'.date('m-d', $dob));
            if ($next < $today) {
                $next = strtotime((date('Y', $today) + 1).'-'.date('m-d', $dob));
            }
            $days = (int) round(($next - $today) / 86400);
            if ($days <= 30) {
                $r['days_until'] = $days;
                $out[] = $r;
            }
        }
        usort($out, function ($a, $b) { return $a['days_until'] - $b['days_until']; });
        return array('success' => true, 'data' => self::enrich($out, 'pet_id'));
    }
}
