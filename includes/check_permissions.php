<?php
/**
 * Permission Check Functions - Works with user_permissions + permissions tables
 * Path: /includes/check_permissions.php
 * 
 * Usage in any page:
 *   require_once '../../includes/check_permissions.php';
 *   
 *   // Check if user can view
 *   if (!hasPermission($_SESSION['user_id'], 'customers', 'view')) {
 *       header('Location: /no-permissions.php');
 *       exit();
 *   }
 *   
 *   // Check if user can add (for showing/hiding add button)
 *   $can_add = hasPermission($_SESSION['user_id'], 'customers', 'add');
 *   
 *   // Check if user can edit (for showing/hiding edit button)
 *   $can_edit = hasPermission($_SESSION['user_id'], 'customers', 'edit');
 */

/**
 * Check if user is admin
 */
if (!function_exists('yaman_app_path')) {
    require_once __DIR__ . '/PermissionManager.php';
}

/**
 * Enforce access at the route boundary, including direct POST/AJAX endpoints.
 * Module scripts already include this helper; unknown routes fail closed to admins.
 */
if (!function_exists('yaman_enforce_module_route_permission')) {
    function yaman_enforce_module_route_permission(): void
    {
        if (defined('YAMAN_SKIP_ROUTE_PERMISSION')) return;
        $root = realpath(__DIR__ . '/../modules');
        $script = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
        if (!$root || !$script || strpos(str_replace('\\', '/', $script), str_replace('\\', '/', $root) . '/') !== 0) return;
        if (session_status() !== PHP_SESSION_ACTIVE) session_start();
        if (empty($_SESSION['user_id'])) {
            http_response_code(401);
            exit('يرجى تسجيل الدخول.');
        }

        $relative = str_replace('\\', '/', substr($script, strlen($root) + 1));
        $parts = explode('/', $relative);
        $area = $parts[0] ?? '';
        $name = basename($relative);
        $route = strtolower($relative);
        if (str_starts_with($route, 'backup/')) {
            if (!isUserAdmin($_SESSION['user_id'], $GLOBALS['db'])) { http_response_code(403); exit('ليس لديك صلاحية للوصول إلى النسخ الاحتياطي.'); }
            return;
        }
        if ($area === 'orders' && str_starts_with($route, 'orders/api/approve_order.php')) {
            if (hasPermission($_SESSION['user_id'], 'orders', 'approve') || hasPermission($_SESSION['user_id'], 'order_approval', 'approve')) return;
            http_response_code(403); exit('ليس لديك صلاحية لاعتماد الطلبات.');
        }
        if ($area === 'orders' && str_starts_with($route, 'orders/api/reject_order.php')) {
            if (hasPermission($_SESSION['user_id'], 'orders', 'reject') || hasPermission($_SESSION['user_id'], 'order_approval', 'reject')) return;
            http_response_code(403); exit('ليس لديك صلاحية لرفض الطلبات.');
        }
        $moduleMap = [
            'accounting' => 'accounting_settings', 'bank_accounts' => 'bank_accounts',
            'baskets' => 'inventory', 'categories' => 'categories', 'cities' => 'cities',
            'colors' => 'colors', 'coupons' => 'coupons', 'customer_invoices' => 'customer_invoices',
            'customer_types' => 'customer_types', 'customers' => 'customers', 'employees' => 'employees',
            'expenses' => 'expenses', 'financial' => 'financial', 'financial_review' => 'financial_review',
            'inventory' => 'inventory', 'loyalty_cards' => 'loyalty_cards', 'loyalty-cards' => 'loyalty_cards',
            'manage_status' => 'statuses', 'orders' => 'sales', 'payments' => 'payments',
            'products' => 'products', 'purchase_cards' => 'purchase_cards', 'purchase_groups' => 'purchase_groups',
            'purchases' => 'inventory', 'reports' => 'financial', 'settings' => 'settings',
            'shipping' => 'shipping', 'shop_coupons' => 'shop_coupons', 'sorting' => 'sorting',
            'suppliers' => 'suppliers', 'whatsapp' => 'whatsapp',
        ];
        $module = $moduleMap[$area] ?? null;

        // Reports have their own explicit allow-list and module mapping.
        if ($area === 'reports') {
            if (!defined('YAMAN_REPORT_ACCESS_CHECKED')) {
                define('YAMAN_REPORT_ACCESS_CHECKED', true);
                require __DIR__ . '/report_access.php';
            }
            return;
        }

        // These routes grant broad system access and are administrator-only.
        $adminOnly = ['financial/employee-', 'financial/employee_', 'settings/install_phpmailer', 'settings/smtp_test.php'];
        foreach ($adminOnly as $prefix) {
            if (str_starts_with($route, $prefix) && !isUserAdmin($_SESSION['user_id'], $GLOBALS['db'])) {
                http_response_code(403); exit('ليس لديك صلاحية للوصول إلى هذه الصفحة.');
            }
        }
        if ($area === 'orders' && in_array($name, ['shop_order_view.php', 'shop_order_download.php'], true)) {
            $permission = $name === 'shop_order_download.php' ? ['shop_orders', 'download'] : ['shop_orders', 'view'];
            if (!hasPermission($_SESSION['user_id'], ...$permission)) { http_response_code(403); exit('ليس لديك صلاحية للوصول إلى هذا الطلب.'); }
            return;
        }
        if ($area === 'accounting') {
            $module = 'accounting_settings';
        }
        if ($area === 'orders' && $name === 'view_approval.php') {
            if (!canOpenOrderApprovalDetail($_SESSION['user_id'])) { http_response_code(403); exit('ليس لديك صلاحية لعرض طلبات المتجر.'); }
            return;
        }
        if (!$module) {
            if (!isUserAdmin($_SESSION['user_id'], $GLOBALS['db'])) {
                http_response_code(403); exit('هذه الصفحة غير متاحة لهذا الحساب.');
            }
            return;
        }

        $write = in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['POST', 'PUT', 'PATCH', 'DELETE'], true);
        $action = $write ? 'edit' : 'view';
        if ($area === 'orders' && $name === 'create.php') $action = 'add';
        if ($area === 'orders' && in_array($name, ['update_order.php', 'edit.php', 'process_order.php', 'add_payment.php', 'sync_invoices.php', 'sync_customer_invoices.php', 'auto_create_invoice.php'], true)) $action = 'edit';
        if ($area === 'customers' && in_array($name, ['add.php', 'add_customer_card.php'], true)) $action = 'add';
        if ($area === 'customers' && in_array($name, ['edit.php', 'edit_invoice.php', 'edit_customer_card.php'], true)) $action = 'edit';
        if ($area === 'payments' && in_array($name, ['add.php', 'customer_refund.php'], true)) $action = 'add';
        if ($area === 'financial' && $name === 'transaction-add.php') $action = 'add';
        if ($area === 'purchases' && in_array($name, ['basket_complete.php', 'add.php', 'add_new.php', 'add_basket.php', 'create_invoice.php', 'save_basket.php'], true)) $action = 'add';
        if ($area === 'shipping' && $name === 'add.php') $action = 'add';
        if ($area === 'expenses' && $name === 'add.php') $action = 'add';
        if ($area === 'orders' && in_array($name, ['shop_orders_manage.php'], true)) $action = $write ? 'edit' : 'view';
        if (preg_match('~(?:^|/)(add|create|store|process|approve|reject|transfer|delete|remove|update|edit|save|sync|mark_reviewed|auto_create_invoice|add_payment|send|toggle|deactivate|upload|import|export_report)[^/]*\.php$~', $route, $match)) {
            $verb = strtolower($match[1] ?? '');
            $action = in_array($verb, ['add', 'create', 'store'], true) ? 'add' : (in_array($verb, ['delete', 'remove'], true) ? 'delete' : 'edit');
        }
        if ($name === 'index.php' && $write) $action = 'edit';
        if ($module === 'accounting_settings' && !isUserAdmin($_SESSION['user_id'], $GLOBALS['db'])) {
            $module = 'financial';
            if ($write) $action = 'edit';
        }

        // Approval APIs use their dedicated permission set where available.
        if ($area === 'orders' && str_starts_with($route, 'orders/api/')) {
            $approvalAction = str_contains($route, 'approve_order') ? 'approve' : (str_contains($route, 'reject_order') ? 'reject' : null);
            if ($approvalAction) {
                if (canApproveOrderApprovals($_SESSION['user_id']) && $approvalAction === 'approve') return;
                if (canRejectOrderApprovals($_SESSION['user_id']) && $approvalAction === 'reject') return;
                http_response_code(403); exit('ليس لديك صلاحية لتنفيذ هذا الإجراء.');
            }
            if (str_contains($route, 'get_approval_details') && !canOpenOrderApprovalDetail($_SESSION['user_id'])) { http_response_code(403); exit('ليس لديك صلاحية لعرض الطلب.'); }
        }
        if ($area === 'orders' && $name === 'approve_order.php') {
            if (!canApproveOrderApprovals($_SESSION['user_id'])) { http_response_code(403); exit('ليس لديك صلاحية لاعتماد الطلبات.'); }
            return;
        }
        if ($area === 'orders' && $name === 'reject_order.php') {
            if (!canRejectOrderApprovals($_SESSION['user_id'])) { http_response_code(403); exit('ليس لديك صلاحية لرفض الطلبات.'); }
            return;
        }

        if (!hasPermission($_SESSION['user_id'], $module, $action)) {
            // Existing UI permission checks use the product-level alias 'orders'.
            if ($area === 'orders' && hasPermission($_SESSION['user_id'], 'orders', $action)) return;
            if (in_array($area, ['baskets', 'purchases'], true) && hasPermission($_SESSION['user_id'], 'baskets', $action)) return;
            if ($area === 'reports' && hasPermission($_SESSION['user_id'], 'reports', 'view')) return;
            http_response_code(403);
            exit('ليس لديك صلاحية لتنفيذ هذا الإجراء.');
        }
    }
}

function isUserAdmin($user_id, $db) {
    if (!$db instanceof PDO) {
        return false;
    }
    static $cache = [];
    
    if (isset($cache[$user_id])) {
        return $cache[$user_id];
    }
    
    try {
        $stmt = $db->prepare("SELECT is_admin FROM users WHERE id = ?");
        $stmt->execute([$user_id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $cache[$user_id] = ($result && $result['is_admin'] == 1);
        return $cache[$user_id];
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Check if user has a specific permission
 * 
 * @param int $user_id User ID
 * @param string $module Module key (e.g., 'customers', 'orders', 'baskets')
 * @param string $permission_type Permission type: 'view', 'edit', 'add'
 * @return bool
 */
function hasPermission($user_id, $module, $permission_type = 'view') {
    global $db;
    
    // Admins have all permissions
    if (isUserAdmin($user_id, $db)) {
        return true;
    }
    
    // Older permission catalogs use create/manage instead of add/edit/delete.
    $permission_types = match ($permission_type) {
        'add' => ['add', 'create'],
        'edit' => ['edit', 'manage'],
        'delete' => ['delete', 'manage'],
        default => ['view', 'module', 'manage', 'edit', 'create', 'add'],
    };
    $modules = [$module];
    if ($module === 'orders') $modules[] = 'sales';
    if (in_array($module, ['baskets', 'purchases'], true)) $modules[] = 'baskets';
    $permission_keys = [];
    foreach (array_unique($modules) as $module_name) {
        foreach ($permission_types as $type) $permission_keys[] = $module_name . '_' . $type;
    }
    if ($permission_type === 'view') {
        foreach (['add', 'create', 'edit', 'manage'] as $type) {
            foreach (array_unique($modules) as $module_name) $permission_keys[] = $module_name . '_' . $type;
        }
        // Approval permissions have dedicated keys in the employee permission UI.
        // Older catalogs store them with dot notation and may leave permission_type='module'.
        if (in_array($permission_type, ['approve', 'reject'], true)) {
            $permission_types = [$permission_type, 'module'];
            foreach (array_unique($modules) as $module_name) {
                $permission_keys[] = $module_name . '_' . $permission_type;
                $permission_keys[] = $module_name . '.' . $permission_type;
            }
        }
        if ($permission_type === 'download') {
            $permission_types = ['download', 'module'];
            foreach (array_unique($modules) as $module_name) {
                $permission_keys[] = $module_name . '_download';
                $permission_keys[] = $module_name . '.download';
            }
        }
    }
    if ($module === 'employees' && $permission_type === 'view') $permission_keys[] = 'employees_manage_permissions';
    
    try {
        $stmt = $db->prepare("
            SELECT COUNT(*) as count 
            FROM user_permissions up
            JOIN permissions p ON up.permission_id = p.id
            WHERE up.user_id = ? 
            AND (p.permission_key IN (" . implode(',', array_fill(0, count($permission_keys), '?')) . ")
                 OR (p.module_name IN (" . implode(',', array_fill(0, count(array_unique($modules)), '?')) . ")
                     AND p.permission_type IN (" . implode(',', array_fill(0, count($permission_types), '?')) . ")))
        ");
        $stmt->execute(array_merge([$user_id], $permission_keys, array_unique($modules), $permission_types));
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        
        return $result['count'] > 0;
    } catch (PDOException $e) {
        // Log error but don't expose it
        error_log("Permission check error: " . $e->getMessage());
        return false;
    }
}

// Run after all permission helpers are defined so route checks can call them safely.
if (isset($db) || isset($GLOBALS['db'])) {
    yaman_enforce_module_route_permission();
}

/**
 * Get all permissions for a user (cached)
 */
function getUserPermissions($user_id) {
    global $db;
    static $cache = [];
    
    if (isset($cache[$user_id])) {
        return $cache[$user_id];
    }
    
    // Admins have all permissions
    if (isUserAdmin($user_id, $db)) {
        $cache[$user_id] = ['is_admin' => true];
        return $cache[$user_id];
    }
    
    try {
        $stmt = $db->prepare("
            SELECT p.permission_key, p.module_name, p.permission_type
            FROM user_permissions up
            JOIN permissions p ON up.permission_id = p.id
            WHERE up.user_id = ?
        ");
        $stmt->execute([$user_id]);
        
        $permissions = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $permissions[$row['permission_key']] = true;
            
            // Also store by module for easier access
            if (!isset($permissions['modules'][$row['module_name']])) {
                $permissions['modules'][$row['module_name']] = [];
            }
            $permissions['modules'][$row['module_name']][] = $row['permission_type'];
        }
        
        $cache[$user_id] = $permissions;
        return $permissions;
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * Check permission and redirect if not allowed
 */
function requirePermission($user_id, $module, $permission_type = 'view', $redirect_url = null) {
    if (!hasPermission($user_id, $module, $permission_type)) {
        if ($redirect_url === null) {
            $redirect_url = yaman_app_path('/no-permissions.php');
        }
        
        $_SESSION['error_message'] = 'ليس لديك صلاحية للوصول إلى هذه الصفحة';
        header('Location: ' . $redirect_url);
        exit();
    }
}

/**
 * Check if user can access module (has any permission for it)
 */
function canAccessModule($user_id, $module) {
    return hasPermission($user_id, $module, 'view');
}

/**
 * Check if user can add in module
 */
function canAdd($user_id, $module) {
    return hasPermission($user_id, $module, 'add');
}

/**
 * Check if user can edit in module
 */
function canEdit($user_id, $module) {
    return hasPermission($user_id, $module, 'edit');
}

/**
 * Check if user can view in module
 */
function canView($user_id, $module) {
    return hasPermission($user_id, $module, 'view');
}

/**
 * Get first permitted page for user (for redirect after login)
 */
function getFirstPermittedPage($user_id) {
    global $db;
    
    // Admin goes to dashboard
    if (isUserAdmin($user_id, $db)) {
        return '/index.php';
    }
    
    // Module routes mapping
    $module_routes = [
        'dashboard' => '/index.php',
        'customers' => '/modules/customers/index.php',
        'orders' => '/modules/orders/index.php',
        'baskets' => '/modules/purchases/show_baskets.php',
        'purchase_groups' => '/modules/purchases/groups/index.php',
        'purchase_cards' => '/modules/purchase_cards/index.php',
        'financial' => '/modules/financial/index.php',
        'reports' => '/modules/reports/index.php',
    ];
    
    // Check each module for view permission
    foreach ($module_routes as $module => $route) {
        if (hasPermission($user_id, $module, 'view')) {
            return $route;
        }
    }
    
    // Default fallback
    return '/index.php';
}

/**
 * Legacy function aliases for backward compatibility
 * These accept optional parameters to maintain compatibility with old code
 */
function canViewOrders($user_id = null, $db = null) {
    $uid = $user_id ?? ($_SESSION['user_id'] ?? 0);
    return hasPermission($uid, 'orders', 'view');
}

function canEditOrders($user_id = null, $db = null) {
    $uid = $user_id ?? ($_SESSION['user_id'] ?? 0);
    return hasPermission($uid, 'orders', 'edit');
}

function canAddOrders($user_id = null, $db = null) {
    $uid = $user_id ?? ($_SESSION['user_id'] ?? 0);
    return hasPermission($uid, 'orders', 'add');
}

function canDeleteOrders($user_id = null, $db = null) {
    $uid = $user_id ?? ($_SESSION['user_id'] ?? 0);
    return hasPermission($uid, 'orders', 'edit'); // delete = edit permission
}

function canViewCustomers($user_id = null, $db = null) {
    $uid = $user_id ?? ($_SESSION['user_id'] ?? 0);
    return hasPermission($uid, 'customers', 'view');
}

function canEditCustomers($user_id = null, $db = null) {
    $uid = $user_id ?? ($_SESSION['user_id'] ?? 0);
    return hasPermission($uid, 'customers', 'edit');
}

function canAddCustomers($user_id = null, $db = null) {
    $uid = $user_id ?? ($_SESSION['user_id'] ?? 0);
    return hasPermission($uid, 'customers', 'add');
}

function canDeleteCustomers($user_id = null, $db = null) {
    $uid = $user_id ?? ($_SESSION['user_id'] ?? 0);
    return hasPermission($uid, 'customers', 'edit'); // delete = edit permission
}

/**
 * Order approvals (customer self-service) — list page access.
 * Allows users with orders view and/or order_approval view/approve/reject.
 */
function canAccessOrderApprovalsPage($user_id = null) {
    global $db;
    $uid = $user_id ?? ($_SESSION['user_id'] ?? 0);
    if (isUserAdmin($uid, $db)) {
        return true;
    }
    return hasPermission($uid, 'orders', 'view')
        || hasPermission($uid, 'order_approval', 'view')
        || hasPermission($uid, 'order_approval', 'approve')
        || hasPermission($uid, 'order_approval', 'reject');
}

/** Open approval detail / perform workflow (legacy: full orders edit). */
function canOpenOrderApprovalDetail($user_id = null) {
    global $db;
    $uid = $user_id ?? ($_SESSION['user_id'] ?? 0);
    if (isUserAdmin($uid, $db)) {
        return true;
    }
    return hasPermission($uid, 'order_approval', 'approve')
        || hasPermission($uid, 'order_approval', 'reject')
        || hasPermission($uid, 'order_approval', 'view')
        || hasPermission($uid, 'orders', 'edit');
}

function canApproveOrderApprovals($user_id = null) {
    $uid = $user_id ?? ($_SESSION['user_id'] ?? 0);
    return hasPermission($uid, 'order_approval', 'approve')
        || hasPermission($uid, 'orders', 'edit');
}

function canRejectOrderApprovals($user_id = null) {
    $uid = $user_id ?? ($_SESSION['user_id'] ?? 0);
    return hasPermission($uid, 'order_approval', 'reject')
        || hasPermission($uid, 'orders', 'edit');
}
