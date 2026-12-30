<?php
// admin/layout_header.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 1. Check Tenant / Hospital Admin Authentication
if (!isset($_SESSION['user_id']) || (isset($_SESSION['user_type']) && $_SESSION['user_type'] === 'superadmin')) {
    header("Location: ../login.php");
    exit;
}

$current_page = basename($_SERVER['PHP_SELF']);

// OPD Submenu Pages Check
$opd_pages = [
    'opd_appointments.php',
    'opd_registration.php',
    'opd_bills.php',
    'opd_doctor.php',
    'opd_visit_list.php',
    'opd_daily_collection.php'
];
$is_opd_active = in_array($current_page, $opd_pages);

// IPD Submenu Pages Check (NEW)
$ipd_pages = [
    'ipd_admission.php',
    'ipd_doctor_desk.php',
    'ipd_nurse_station.php',
    'ipd_billing.php',
    'ipd_discharge_summary.php',
    'discharge_template_master.php',
    'audit_logs.php'
];
$is_ipd_active = in_array($current_page, $ipd_pages);

// Radiology Module
$radiology_pages = ['radiology.php'];
$is_radiology_active = in_array($current_page, $radiology_pages);

// Facility & Infrastructure Master Check
$facility_pages = [
    'master_buildings.php',
    'master_blocks.php',
    'master_floors.php',
    'master_room_categories.php',
    'master_rooms.php',
    'master_beds.php'
];
$is_facility_active = in_array($current_page, $facility_pages);

// General & Doctor Masters
$general_master_pages = [
    'org_profile.php', 
    'master_states.php',
    'master_city.php',
    'master_financial_year.php',
    'master_centers.php', 
    'users.php', 
    'master_roles.php',
    'patient_master.php', // ADDED PATIENT MASTER HERE
    'master_doctors.php', 
    'master_departments.php',
    'master_qualifications.php', 
    'master_specializations.php',
    'master_days.php',
    'master_payment_modes.php',
    'master_insurance_categories.php', 
    'master_doctor_services.php',
    'master_doctor_tariff.php',
    'master_ipd_tariff.php',
    'master_ipd_units.php'
];

// Prescription Masters Check
$prescription_pages = [
    'master_units.php',
    'frequency_master.php',
    'master_frequency.php',
    'master_frequencies.php',
    'master_meals.php',
    'master_durations.php',
    'master_medicines.php',
    'master_routes.php',
    'master_timings.php',
    'master_prescription_instructions.php',
    'master_symptoms.php',
    'master_diagnoses.php',
    'master_investigations.php',
    'master_vitals.php',
    'master_advices.php',
    'prescription_template_master.php'
];

$is_prescription_active = in_array($current_page, $prescription_pages);

$is_master_active = in_array($current_page, array_merge(
    $general_master_pages,
    $facility_pages,
    $prescription_pages
));

// 2. User Menu Permissions (Dynamic Access Check)
$user_menus = $_SESSION['menu_access'] ?? [];
if (is_string($user_menus)) {
    $user_menus = json_decode($user_menus, true) ?: [];
}
$is_full_admin = !empty($_SESSION['is_admin']) && (int)$_SESSION['is_admin'] === 1;

// Resolve the allotted center name only when an active center exists in master_centers.
// Do not display a stale or non-existent center label when no active center is configured.
$header_center_name = '';
$header_center_id = (int)($_SESSION['center_id'] ?? 0);
if ($header_center_id > 0 && isset($tenant_pdo) && $tenant_pdo instanceof PDO) {
    try {
        $center_stmt = $tenant_pdo->prepare("SELECT center_name FROM master_centers WHERE center_id = ? AND status = 1 LIMIT 1");
        $center_stmt->execute([$header_center_id]);
        $resolved_center = trim((string)($center_stmt->fetchColumn() ?: ''));
        if ($resolved_center !== '') {
            $header_center_name = $resolved_center;
            $_SESSION['center_name'] = $header_center_name;
        } else {
            unset($_SESSION['center_name']);
        }
    } catch (Throwable $e) {
        // Keep the header usable if center allocation/table is not configured.
        $header_center_name = '';
    }
} else {
    unset($_SESSION['center_name']);
}

function has_access($menu_key, $is_full_admin, $user_menus) {
    if ($is_full_admin) return true;
    return in_array($menu_key, $user_menus);
}

function has_any_access($keys, $is_full_admin, $user_menus) {
    if ($is_full_admin) return true;
    foreach ($keys as $k) {
        if (in_array($k, $user_menus)) return true;
    }
    return false;
}

// Dashboard page-level permission guard.
// Keep this before the HTML output so unauthorized users cannot access it by URL.
if ($current_page === 'dashboard.php' && !has_access('dashboard', $is_full_admin, $user_menus)) {
    http_response_code(403);
    exit('Access denied. You do not have permission to access the Dashboard.');
}

// Group Key Arrays for Submenu Visibility
$rx_keys = [
    'rx_units', 'rx_frequency', 'rx_meals', 'rx_durations', 'rx_medicines',
    'rx_symptoms', 'rx_diagnoses', 'rx_investigations', 'rx_vitals', 'rx_advices', 'rx_templates'
];

$fac_keys = [
    'fac_buildings', 'fac_blocks', 'fac_floors', 'fac_room_categories', 'fac_rooms', 'fac_bed'
];

$master_keys = array_merge([
    'masters_org', 'masters_states', 'masters_city', 'masters_financial_year',
    'masters_centers', 'masters_users', 'masters_roles', 'masters_patients', 'masters_doctors', 'masters_departments', // ADDED 'masters_patients'
    'masters_qualifications', 'masters_specializations', 'masters_days',
    'masters_payment_modes', 'masters_insurance_categories', 'masters_doctor_services',
    'masters_doctor_tariff', 'masters_ipd_tariff', 'masters_ipd_units'
], $rx_keys, $fac_keys);

$opd_keys = ['opd_appt', 'opd_reg', 'opd_queue', 'opd_doctor', 'opd_visit_list', 'opd_collection'];
$ipd_keys = ['ipd_adm', 'ipd_doc', 'ipd_nurse', 'ipd_bill', 'ipd_discharge', 'ipd_discharge_templates']; // NEW IPD KEYS
$radiology_keys = ['radiology'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title><?= $page_title ?? 'Hospital Admin Console' ?></title>
    
    <link href="https://fonts.googleapis.com/css2?family=Segoe+UI:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    
    <style>
        :root {
            --sidebar-width: 260px;
            --topbar-height: 60px;
            --sidebar-bg: #1e293b;
            --sidebar-hover: rgba(255, 255, 255, 0.07);
            --sidebar-active: #0284c7;
            --body-bg: #f1f5f9;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: 'Segoe UI', sans-serif;
            background-color: var(--body-bg);
            font-size: 0.9rem;
            color: #334155;
            min-height: 100vh;
            overflow-x: hidden;
        }

        .sidebar {
            width: var(--sidebar-width);
            height: 100vh;
            position: fixed;
            left: 0;
            top: 0;
            background: var(--sidebar-bg);
            display: flex;
            flex-direction: column;
            z-index: 1050;
            transition: transform 0.3s ease-in-out;
        }

        .sidebar-brand {
            height: var(--topbar-height);
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 20px;
            font-weight: 700;
            color: #fff;
            font-size: 1.15rem;
            border-bottom: 1px solid rgba(255,255,255,0.08);
        }

        .sidebar-menu {
            list-style: none;
            padding: 15px 0;
            margin: 0;
            flex-grow: 1;
            overflow-y: auto;
        }

        .sidebar-menu li {
            margin-bottom: 2px;
        }

        .sidebar-link {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 10px 20px;
            color: #94a3b8;
            text-decoration: none;
            font-weight: 500;
            font-size: 0.92rem;
            transition: 0.2s ease;
            background: transparent;
            border: none;
            width: 100%;
            text-align: left;
            cursor: pointer;
        }

        .sidebar-link .link-inner {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .sidebar-link:hover {
            background: var(--sidebar-hover);
            color: #ffffff;
        }

        .sidebar-link.active {
            background: var(--sidebar-active);
            color: #ffffff;
        }

        .submenu-arrow {
            font-size: 0.8rem;
            transition: transform 0.3s ease;
        }

        .sidebar-link[aria-expanded="true"] .submenu-arrow {
            transform: rotate(180deg);
        }

        .submenu-items {
            list-style: none;
            padding: 4px 0 6px 15px;
            margin: 0;
            background: rgba(0, 0, 0, 0.15);
        }

        .submenu-items a, .nested-toggle-btn {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 8px 15px;
            color: #94a3b8;
            text-decoration: none;
            font-size: 0.85rem;
            transition: all 0.2s;
            border-radius: 4px;
            background: transparent;
            border: none;
            width: 100%;
            text-align: left;
            cursor: pointer;
        }

        .nested-toggle-btn {
            justify-content: space-between;
        }

        .nested-toggle-btn[aria-expanded="true"] .nested-arrow {
            transform: rotate(180deg);
        }

        .nested-arrow {
            font-size: 0.75rem;
            transition: transform 0.2s ease;
        }

        .submenu-items a:hover, .nested-toggle-btn:hover {
            color: #ffffff;
            background: rgba(255, 255, 255, 0.05);
        }

        .submenu-items a.active-child {
            color: #38bdf8;
            font-weight: 600;
            background: rgba(2, 132, 199, 0.15);
        }

        .nested-submenu-items {
            list-style: none;
            padding: 3px 0 5px 12px;
            margin: 0;
            background: rgba(0, 0, 0, 0.25);
            border-left: 2px solid #0284c7;
            margin-left: 15px;
        }

        .nested-submenu-items a {
            padding: 6px 12px;
            font-size: 0.82rem;
        }

        .main-wrapper {
            margin-left: var(--sidebar-width);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            transition: margin-left 0.3s ease-in-out;
        }

        .topbar {
            height: var(--topbar-height);
            background: #ffffff;
            border-bottom: 1px solid #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 25px;
            position: sticky;
            top: 0;
            z-index: 1000;
        }

        .content {
            padding: 25px;
            flex-grow: 1;
        }


        /* IPD Admission-only bed counters: plain colored text, not cards */
        .ipd-header-bed-stats {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            flex-wrap: wrap;
            column-gap: 12px;
            row-gap: 3px;
            margin-right: 4px;
            flex: 0 1 auto;
            line-height: 1.2;
            white-space: nowrap;
        }
        .ipd-header-bed-stat {
            display: inline-flex;
            align-items: baseline;
            gap: 4px;
            padding: 0;
            margin: 0;
            border: 0;
            border-radius: 0;
            background: transparent !important;
            box-shadow: none !important;
            color: #334155;
        }
        .ipd-header-bed-stat i { display: none; }
        .ipd-header-bed-stat .stat-label {
            display: inline;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .1px;
        }
        .ipd-header-bed-stat .stat-value {
            display: inline;
            margin: 0;
            font-size: 14px;
            font-weight: 800;
        }
        .ipd-header-bed-stat.total { color: #343a40; }
        .ipd-header-bed-stat.available { color: #198754; }
        .ipd-header-bed-stat.occupied { color: #dc3545; }
        .ipd-header-bed-stat + .ipd-header-bed-stat {
            border-left: 1px solid #dbe2ea;
            padding-left: 12px;
        }
        @media (max-width: 767.98px) {
            .ipd-header-bed-stats { column-gap: 7px; }
            .ipd-header-bed-stat .stat-label { font-size: 9px; }
            .ipd-header-bed-stat .stat-value { font-size: 12px; }
            .ipd-header-bed-stat + .ipd-header-bed-stat { padding-left: 7px; }
        }
        @media (max-width: 480px) {
            .ipd-header-bed-stats {
                white-space: normal;
                justify-content: flex-start;
                column-gap: 6px;
            }
            .ipd-header-bed-stat .stat-label { font-size: 8px; }
            .ipd-header-bed-stat .stat-value { font-size: 11px; }
            .ipd-header-bed-stat + .ipd-header-bed-stat { padding-left: 6px; }
        }

        .btn-logout {
            background-color: #fee2e2;
            color: #dc2626;
            border: 1px solid #fecaca;
            font-size: 0.8rem;
            font-weight: 600;
            padding: 5px 12px;
            border-radius: 6px;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            transition: all 0.2s;
        }

        .btn-logout:hover {
            background-color: #dc2626;
            color: #ffffff;
            border-color: #dc2626;
        }

        .sidebar-overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100vw;
            height: 100vh;
            background: rgba(15, 23, 42, 0.6);
            backdrop-filter: blur(2px);
            z-index: 1040;
            display: none;
        }

        .sidebar-overlay.show {
            display: block;
        }

        /* Desktop sidebar collapse: let the page use the full width */
        @media (min-width: 992px) {
            .sidebar {
                transform: translateX(0);
                transition: width 0.25s ease-in-out, transform 0.3s ease-in-out;
            }

            /* Collapsed mode: keep a slim icon rail instead of hiding the sidebar */
            body.sidebar-collapsed .sidebar {
                width: 72px;
                transform: translateX(0);
                overflow: visible;
            }

            body.sidebar-collapsed .main-wrapper {
                margin-left: 72px;
            }

            body.sidebar-collapsed .sidebar-brand {
                justify-content: center;
                padding: 0 8px;
                overflow: hidden;
            }

            body.sidebar-collapsed .sidebar-brand > span {
                font-size: 0;
                white-space: nowrap;
            }

            body.sidebar-collapsed .sidebar-brand > span i {
                font-size: 1.15rem;
                margin-right: 0 !important;
            }

            body.sidebar-collapsed .sidebar-brand #sidebarCloseBtn,
            body.sidebar-collapsed .sidebar-link > .submenu-arrow,
            body.sidebar-collapsed .nested-toggle-btn > .nested-arrow {
                display: none !important;
            }

            body.sidebar-collapsed .sidebar-menu {
                overflow: visible;
                padding-top: 10px;
            }

            body.sidebar-collapsed .sidebar-menu > li {
                position: relative;
                margin: 3px 7px;
            }

            body.sidebar-collapsed .sidebar-link {
                justify-content: center;
                padding: 12px 0;
                border-radius: 8px;
                white-space: nowrap;
            }

            body.sidebar-collapsed .sidebar-link .link-inner {
                justify-content: center;
                width: 100%;
                gap: 0;
            }

            body.sidebar-collapsed .sidebar-link .link-inner > span {
                display: none !important;
            }

            /* Hide nested lists in rail mode; their parent icons remain available */
            body.sidebar-collapsed .sidebar-menu .collapse {
                display: none !important;
            }

            /* Hover label for each icon in the collapsed rail */
            body.sidebar-collapsed .sidebar-menu > li > .sidebar-link::after {
                content: attr(data-tooltip);
                position: absolute;
                left: calc(100% + 10px);
                top: 50%;
                transform: translateY(-50%);
                padding: 8px 11px;
                border-radius: 6px;
                background: #0f172a;
                color: #fff;
                font-size: 12px;
                font-weight: 500;
                line-height: 1.2;
                white-space: nowrap;
                box-shadow: 0 5px 18px rgba(15, 23, 42, .22);
                opacity: 0;
                visibility: hidden;
                pointer-events: none;
                z-index: 2000;
            }

            body.sidebar-collapsed .sidebar-menu > li > .sidebar-link:hover::after,
            body.sidebar-collapsed .sidebar-menu > li > .sidebar-link:focus-visible::after {
                opacity: 1;
                visibility: visible;
            }
        }

        @media (max-width: 991.98px) {
            .sidebar {
                transform: translateX(-100%);
            }
            .sidebar.show {
                transform: translateX(0);
                box-shadow: 4px 0 20px rgba(0, 0, 0, 0.3);
            }
            .main-wrapper {
                margin-left: 0 !important;
            }
            .topbar {
                padding: 0 15px;
            }
            .content {
                padding: 15px;
            }
        }

        /* Arrow indicates the sidebar direction */
        #sidebarToggleIcon {
            display: inline-block;
            transition: transform 0.25s ease;
        }
        body.sidebar-collapsed #sidebarToggleIcon {
            transform: rotate(180deg);
        }

        /* Sidebar menu text capitalization fix */
        .sidebar-menu .sidebar-link,
        .sidebar-menu .submenu-items a,
        .sidebar-menu .nested-submenu-items a,
        .sidebar-menu .nested-toggle-btn {
            text-transform: none !important;
        }
    </style>
</head>
<body>

<div class="sidebar-overlay" id="sidebarOverlay"></div>

<aside class="sidebar" id="sidebarMenu">
    <div class="sidebar-brand">
        <span><i class="bi bi-hospital-fill text-primary me-2"></i> Clinic Panel</span>
        <button class="btn btn-sm text-white d-lg-none p-0" id="sidebarCloseBtn" type="button">
            <i class="bi bi-x-lg fs-5"></i>
        </button>
    </div>
    
    <ul class="sidebar-menu">
        <!-- 1. DASHBOARD -->
        <?php if (has_access('dashboard', $is_full_admin, $user_menus)): ?>
        <li>
            <a href="dashboard.php" class="sidebar-link <?= ($current_page == 'dashboard.php') ? 'active' : '' ?>">
                <div class="link-inner">
                    <i class="bi bi-speedometer2"></i>
                    <span>Dashboard</span>
                </div>
            </a>
        </li>
        <?php endif; ?>

        <!-- 2. MASTERS MODULE -->
        <?php if (has_any_access($master_keys, $is_full_admin, $user_menus)): ?>
        <li>
            <button class="sidebar-link <?= $is_master_active ? 'text-white' : '' ?>" 
                    type="button" 
                    data-bs-toggle="collapse" 
                    data-bs-target="#adminMasterSubmenu" 
                    aria-expanded="<?= $is_master_active ? 'true' : 'false' ?>" 
                    aria-controls="adminMasterSubmenu">
                <div class="link-inner">
                    <i class="bi bi-database-fill-gear text-primary"></i>
                    <span>Masters</span>
                </div>
                <i class="bi bi-chevron-down submenu-arrow"></i>
            </button>
            
            <div class="collapse <?= $is_master_active ? 'show' : '' ?>" id="adminMasterSubmenu">
                <ul class="submenu-items">
                    <!-- General Masters -->
                    <?php if (has_access('masters_org', $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="org_profile.php" class="<?= ($current_page == 'org_profile.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-building"></i> Hospital Profile
                        </a>
                    </li>
                    <?php endif; ?>

                    <?php if (has_access('masters_states', $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="master_states.php" class="<?= ($current_page == 'master_states.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-map"></i> Master States
                        </a>
                    </li>
                    <?php endif; ?>

                    <?php if (has_access('masters_city', $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="master_city.php" class="<?= ($current_page == 'master_city.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-geo-alt"></i> City Master
                        </a>
                    </li>
                    <?php endif; ?>

                    <?php if (has_access('masters_financial_year', $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="master_financial_year.php" class="<?= ($current_page == 'master_financial_year.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-calendar-check"></i> Financial Year Master
                        </a>
                    </li>
                    <?php endif; ?>

                    <?php if (has_access('masters_centers', $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="master_centers.php" class="<?= ($current_page == 'master_centers.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-geo-alt"></i> Centers / Branches
                        </a>
                    </li>
                    <?php endif; ?>

                    <?php if (has_access('masters_users', $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="users.php" class="<?= ($current_page == 'users.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-people"></i> Staff & Users
                        </a>
                    </li>
                    <?php endif; ?>

                    <?php if (has_access('masters_roles', $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="master_roles.php" class="<?= ($current_page == 'master_roles.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-person-gear"></i> Role Master
                        </a>
                    </li>
                    <?php endif; ?>

                    <!-- ADDED PATIENT MASTER -->
                    <?php if (has_access('masters_patients', $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="patient_master.php" class="<?= ($current_page == 'patient_master.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-person-lines-fill"></i> Patient Master
                        </a>
                    </li>
                    <?php endif; ?>

                    <!-- Doctor Masters -->
                    <?php if (has_access('masters_doctors', $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="master_doctors.php" class="<?= ($current_page == 'master_doctors.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-person-badge"></i> Doctors & Schedules
                        </a>
                    </li>
                    <?php endif; ?>

                    <?php if (has_access('masters_departments', $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="master_departments.php" class="<?= ($current_page == 'master_departments.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-diagram-3"></i> Departments
                        </a>
                    </li>
                    <?php endif; ?>

                    <?php if (has_access('masters_qualifications', $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="master_qualifications.php" class="<?= ($current_page == 'master_qualifications.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-mortarboard"></i> Qualifications
                        </a>
                    </li>
                    <?php endif; ?>

                    <?php if (has_access('masters_specializations', $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="master_specializations.php" class="<?= ($current_page == 'master_specializations.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-heart-pulse"></i> Specializations
                        </a>
                    </li>
                    <?php endif; ?>

                    <?php if (has_access('masters_days', $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="master_days.php" class="<?= ($current_page == 'master_days.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-calendar-day"></i> Working Days
                        </a>
                    </li>
                    <?php endif; ?>

                    <?php if (has_access('masters_payment_modes', $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="master_payment_modes.php" class="<?= ($current_page == 'master_payment_modes.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-wallet2"></i> Payment Modes
                        </a>
                    </li>
                    <?php endif; ?>

                    <?php if (has_access('masters_insurance_categories', $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="master_insurance_categories.php" class="<?= ($current_page == 'master_insurance_categories.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-folder-check"></i> Category & Insurance
                        </a>
                    </li>
                    <?php endif; ?>

                    <?php if (has_access('masters_doctor_services', $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="master_doctor_services.php" class="<?= ($current_page == 'master_doctor_services.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-gear-fill"></i> Doctor Service Master
                        </a>
                    </li>
                    <?php endif; ?>

                    <?php if (has_access('masters_doctor_tariff', $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="master_doctor_tariff.php" class="<?= ($current_page == 'master_doctor_tariff.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-currency-rupee"></i> Doctor Tariff Master
                        </a>
                    </li>
                    <?php endif; ?>

                    <?php if (has_any_access(['masters_ipd_tariff', 'ipd_bill'], $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="master_ipd_tariff.php" class="<?= ($current_page == 'master_ipd_tariff.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-hospital-fill"></i> IPD Charge &amp; Tariff Master
                        </a>
                    </li>
                    <?php endif; ?>

                    <?php if (has_any_access(['masters_ipd_units', 'masters_ipd_tariff', 'ipd_bill'], $is_full_admin, $user_menus)): ?>
                    <li>
                        <a href="master_ipd_units.php" class="<?= ($current_page == 'master_ipd_units.php') ? 'active-child' : '' ?>">
                            <i class="bi bi-rulers"></i> IPD Unit Master
                        </a>
                    </li>
                    <?php endif; ?>

                    <!-- Prescription Masters Submenu -->
                    <?php if (has_any_access($rx_keys, $is_full_admin, $user_menus)): ?>
                    <li>
                        <button class="nested-toggle-btn <?= $is_prescription_active ? 'text-warning fw-bold' : '' ?>"
                                type="button"
                                data-bs-toggle="collapse"
                                data-bs-target="#nestedPrescriptionSubmenu"
                                aria-expanded="<?= $is_prescription_active ? 'true' : 'false' ?>"
                                aria-controls="nestedPrescriptionSubmenu">
                            <span>
                                <i class="bi bi-prescription2 text-warning me-2"></i>
                                Prescription Masters
                            </span>
                            <i class="bi bi-chevron-down nested-arrow"></i>
                        </button>

                        <div class="collapse <?= $is_prescription_active ? 'show' : '' ?>" id="nestedPrescriptionSubmenu">
                            <ul class="nested-submenu-items">
                                <?php if (has_access('rx_units', $is_full_admin, $user_menus)): ?>
                                <li>
                                    <a href="master_units.php" class="<?= ($current_page == 'master_units.php') ? 'active-child' : '' ?>">
                                        <i class="bi bi-rulers"></i> Unit Master
                                    </a>
                                </li>
                                <?php endif; ?>

                                <?php if (has_access('rx_frequency', $is_full_admin, $user_menus)): ?>
                                <li>
                                    <a href="frequency_master.php" class="<?= ($current_page == 'frequency_master.php') ? 'active-child' : '' ?>">
                                        <i class="bi bi-arrow-repeat"></i> Frequency Master
                                    </a>
                                </li>
                                <?php endif; ?>

                                <?php if (has_access('rx_meals', $is_full_admin, $user_menus)): ?>
                                <li>
                                    <a href="master_meals.php" class="<?= ($current_page == 'master_meals.php') ? 'active-child' : '' ?>">
                                        <i class="bi bi-cup-hot"></i> Meal Master
                                    </a>
                                </li>
                                <?php endif; ?>

                                <?php if (has_access('rx_durations', $is_full_admin, $user_menus)): ?>
                                <li>
                                    <a href="master_durations.php" class="<?= ($current_page == 'master_durations.php') ? 'active-child' : '' ?>">
                                        <i class="bi bi-hourglass-split"></i> Duration Master
                                    </a>
                                </li>
                                <?php endif; ?>

                                <?php if (has_access('rx_medicines', $is_full_admin, $user_menus)): ?>
                                <li>
                                    <a href="master_medicines.php" class="<?= ($current_page == 'master_medicines.php') ? 'active-child' : '' ?>">
                                        <i class="bi bi-capsule"></i> Medicine Master
                                    </a>
                                </li>
                                <?php endif; ?>

                                <?php if (has_access('rx_symptoms', $is_full_admin, $user_menus)): ?>
                                <li>
                                    <a href="master_symptoms.php" class="<?= ($current_page == 'master_symptoms.php') ? 'active-child' : '' ?>">
                                        <i class="bi bi-activity"></i> Symptom Master
                                    </a>
                                </li>
                                <?php endif; ?>

                                <?php if (has_access('rx_diagnoses', $is_full_admin, $user_menus)): ?>
                                <li>
                                    <a href="master_diagnoses.php" class="<?= ($current_page == 'master_diagnoses.php') ? 'active-child' : '' ?>">
                                        <i class="bi bi-clipboard2-pulse"></i> Diagnosis Master
                                    </a>
                                </li>
                                <?php endif; ?>

                                <?php if (has_access('rx_investigations', $is_full_admin, $user_menus)): ?>
                                <li>
                                    <a href="master_investigations.php" class="<?= ($current_page == 'master_investigations.php') ? 'active-child' : '' ?>">
                                        <i class="bi bi-clipboard2-check"></i> Investigation Master
                                    </a>
                                </li>
                                <?php endif; ?>

                                <?php if (has_access('rx_vitals', $is_full_admin, $user_menus)): ?>
                                <li>
                                    <a href="master_vitals.php" class="<?= ($current_page == 'master_vitals.php') ? 'active-child' : '' ?>">
                                        <i class="bi bi-heart-pulse"></i> Vital Master
                                    </a>
                                </li>
                                <?php endif; ?>

                                <?php if (has_access('rx_advices', $is_full_admin, $user_menus)): ?>
                                <li>
                                    <a href="master_advices.php" class="<?= ($current_page == 'master_advices.php') ? 'active-child' : '' ?>">
                                        <i class="bi bi-chat-left-text"></i> Advices Master
                                    </a>
                                </li>
                                <?php endif; ?>

                                <?php if (has_access('rx_templates', $is_full_admin, $user_menus)): ?>
                                <li>
                                    <a href="prescription_template_master.php" class="<?= ($current_page == 'prescription_template_master.php') ? 'active-child' : '' ?>">
                                        <i class="bi bi-file-earmark-medical"></i> Prescription Template Master
                                    </a>
                                </li>
                                <?php endif; ?>
                            </ul>
                        </div>
                    </li>
                    <?php endif; ?>

                    <!-- Facilities / Infrastructure Masters Submenu -->
                    <?php if (has_any_access($fac_keys, $is_full_admin, $user_menus)): ?>
                    <li>
                        <button class="nested-toggle-btn <?= $is_facility_active ? 'text-warning fw-bold' : '' ?>" 
                                type="button" 
                                data-bs-toggle="collapse" 
                                data-bs-target="#nestedFacilitySubmenu" 
                                aria-expanded="<?= $is_facility_active ? 'true' : 'false' ?>" 
                                aria-controls="nestedFacilitySubmenu">
                            <span><i class="bi bi-buildings text-warning me-2"></i> Facilities & Rooms</span>
                            <i class="bi bi-chevron-down nested-arrow"></i>
                        </button>

                        <div class="collapse <?= $is_facility_active ? 'show' : '' ?>" id="nestedFacilitySubmenu">
                            <ul class="nested-submenu-items">
                                <?php if (has_access('fac_buildings', $is_full_admin, $user_menus)): ?>
                                <li><a href="master_buildings.php" class="<?= ($current_page == 'master_buildings.php') ? 'active-child' : '' ?>"><i class="bi bi-building"></i> Buildings</a></li>
                                <?php endif; ?>

                                <?php if (has_access('fac_blocks', $is_full_admin, $user_menus)): ?>
                                <li><a href="master_blocks.php" class="<?= ($current_page == 'master_blocks.php') ? 'active-child' : '' ?>"><i class="bi bi-grid"></i> Blocks</a></li>
                                <?php endif; ?>

                                <?php if (has_access('fac_floors', $is_full_admin, $user_menus)): ?>
                                <li><a href="master_floors.php" class="<?= ($current_page == 'master_floors.php') ? 'active-child' : '' ?>"><i class="bi bi-layers"></i> Floors</a></li>
                                <?php endif; ?>

                                <?php if (has_access('fac_room_categories', $is_full_admin, $user_menus)): ?>
                                <li><a href="master_room_categories.php" class="<?= ($current_page == 'master_room_categories.php') ? 'active-child' : '' ?>"><i class="bi bi-tag"></i> Room Categories</a></li>
                                <?php endif; ?>

                                <?php if (has_access('fac_rooms', $is_full_admin, $user_menus)): ?>
                                <li><a href="master_rooms.php" class="<?= ($current_page == 'master_rooms.php') ? 'active-child' : '' ?>"><i class="bi bi-door-open"></i> Rooms Master</a></li>
                                <?php endif; ?>

                                <?php if (has_access('fac_bed', $is_full_admin, $user_menus)): ?>
                                <li><a href="master_beds.php" class="<?= ($current_page == 'master_beds.php') ? 'active-child' : '' ?>"><i class="bi bi-door-open"></i> Bed Master</a></li>
                                <?php endif; ?>
                            </ul>
                        </div>
                    </li>
                    <?php endif; ?>
                </ul>
            </div>
        </li>
        <?php endif; ?>

        <!-- 3. OPD MODULE -->
        <?php if (has_any_access($opd_keys, $is_full_admin, $user_menus)): ?>
        <li>
            <button class="sidebar-link <?= $is_opd_active ? 'text-white' : '' ?>" 
                    type="button" 
                    data-bs-toggle="collapse" 
                    data-bs-target="#opdMainSubmenu" 
                    aria-expanded="<?= $is_opd_active ? 'true' : 'false' ?>" 
                    aria-controls="opdMainSubmenu">
                <div class="link-inner">
                    <i class="bi bi-person-wheelchair text-info"></i>
                    <span>OPD Services</span>
                </div>
                <i class="bi bi-chevron-down submenu-arrow"></i>
            </button>

            <div class="collapse <?= $is_opd_active ? 'show' : '' ?>" id="opdMainSubmenu">
                <ul class="submenu-items">
                    <?php if (has_access('opd_appt', $is_full_admin, $user_menus)): ?>
                    <li><a href="opd_appointments.php" id="headerAppointmentsLink" class="<?= ($current_page == 'opd_appointments.php') ? 'active-child' : '' ?>"><i class="bi bi-calendar-check"></i> Appointments</a></li>
                    <?php endif; ?>

                    <?php if (has_access('opd_reg', $is_full_admin, $user_menus)): ?>
                    <li><a href="opd_bills.php" class="<?= ($current_page == 'opd_bills.php') ? 'active-child' : '' ?>"><i class="bi bi-receipt"></i> OPD Bills</a></li>
                    <?php endif; ?>

                    <?php if (has_access('opd_doctor', $is_full_admin, $user_menus)): ?>
                    <li><a href="opd_doctor.php" class="<?= ($current_page == 'opd_doctor.php') ? 'active-child' : '' ?>"><i class="bi bi-prescription2"></i> Doctor Desk (Rx)</a></li>
                    <?php endif; ?>

                    <?php if (has_access('opd_collection', $is_full_admin, $user_menus)): ?>
                    <li><a href="opd_daily_collection.php" class="<?= ($current_page == 'opd_daily_collection.php') ? 'active-child' : '' ?>"><i class="bi bi-cash-coin"></i> Daily OPD Collection</a></li>
                    <?php endif; ?>
                    
                    <?php if (has_access('opd_visit_list', $is_full_admin, $user_menus)): ?>
                    <li><a href="opd_visit_list.php" class="<?= ($current_page == 'opd_visit_list.php') ? 'active-child' : '' ?>"><i class="bi bi-journal-medical"></i> OPD Visit List</a></li>
                    <?php endif; ?>
                </ul>
            </div>
        </li>
        <?php endif; ?>

        <!-- 4. IPD MODULE (NEW) -->
        <?php if (has_any_access($ipd_keys, $is_full_admin, $user_menus)): ?>
        <li>
            <button class="sidebar-link <?= $is_ipd_active ? 'text-white' : '' ?>" 
                    type="button" 
                    data-bs-toggle="collapse" 
                    data-bs-target="#ipdMainSubmenu" 
                    aria-expanded="<?= $is_ipd_active ? 'true' : 'false' ?>" 
                    aria-controls="ipdMainSubmenu">
                <div class="link-inner">
                    <i class="bi bi-hospital text-danger"></i>
                    <span>IPD Services</span>
                </div>
                <i class="bi bi-chevron-down submenu-arrow"></i>
            </button>

            <div class="collapse <?= $is_ipd_active ? 'show' : '' ?>" id="ipdMainSubmenu">
                <ul class="submenu-items">
                    <?php if (has_access('ipd_adm', $is_full_admin, $user_menus)): ?>
                    <li><a href="ipd_admission.php" class="<?= ($current_page == 'ipd_admission.php') ? 'active-child' : '' ?>"><i class="bi bi-door-open"></i> Admission & Bed</a></li>
                    <?php endif; ?>

                    <?php if (has_access('ipd_doc', $is_full_admin, $user_menus)): ?>
                    <li><a href="ipd_doctor_desk.php" class="<?= ($current_page == 'ipd_doctor_desk.php') ? 'active-child' : '' ?>"><i class="bi bi-clipboard2-pulse"></i> Doctor Desk (Rounds)</a></li>
                    <?php endif; ?>

                    <?php if (has_access('ipd_nurse', $is_full_admin, $user_menus)): ?>
                    <li><a href="ipd_nurse_station.php" class="<?= ($current_page == 'ipd_nurse_station.php') ? 'active-child' : '' ?>"><i class="bi bi-heart-pulse"></i> Nurse Station</a></li>
                    <?php endif; ?>

                    <?php if (has_access('ipd_bill', $is_full_admin, $user_menus)): ?>
                    <li><a href="ipd_billing.php" class="<?= ($current_page == 'ipd_billing.php') ? 'active-child' : '' ?>"><i class="bi bi-receipt"></i> IPD Billing</a></li>
                    <?php endif; ?>
                    
                    <?php if (has_access('ipd_discharge', $is_full_admin, $user_menus)): ?>
                    <li><a href="ipd_discharge_summary.php" class="<?= ($current_page == 'ipd_discharge_summary.php') ? 'active-child' : '' ?>"><i class="bi bi-file-earmark-medical"></i> Discharge Summary</a></li>
                    <?php endif; ?>
                    <?php if (has_any_access(['ipd_discharge_templates', 'ipd_discharge'], $is_full_admin, $user_menus)): ?>
                    <li><a href="discharge_template_master.php" class="<?= ($current_page == 'discharge_template_master.php') ? 'active-child' : '' ?>"><i class="bi bi-layout-text-window-reverse"></i> Discharge Templates</a></li>
                    <?php endif; ?>
                    <?php if ($is_full_admin): ?>
                    <li><a href="audit_logs.php" class="<?= ($current_page == 'audit_logs.php') ? 'active-child' : '' ?>"><i class="bi bi-shield-check"></i> System Audit Trail</a></li>
                    <?php endif; ?>
                </ul>
            </div>
        </li>
        <?php endif; ?>

        <!-- 5. RADIOLOGY MODULE -->
        <?php if (has_any_access($radiology_keys, $is_full_admin, $user_menus)): ?>
        <li>
            <a href="radiology.php"
               class="sidebar-link <?= $is_radiology_active ? 'active' : '' ?>"
               data-tooltip="Radiology">
                <div class="link-inner">
                    <i class="bi bi-radioactive text-info"></i>
                    <span>Radiology</span>
                </div>
            </a>
        </li>
        <?php endif; ?>

        <?php if ($is_full_admin && his_is_lan_mode()): ?>
        <li>
            <a href="system_update.php"
               class="sidebar-link <?= ($current_page == 'system_update.php') ? 'active' : '' ?>"
               data-tooltip="System Update">
                <div class="link-inner">
                    <i class="bi bi-cloud-arrow-down text-success"></i>
                    <span>System Update</span>
                </div>
            </a>
        </li>
        <?php endif; ?>

    </ul>
</aside>

<div class="main-wrapper">
    <header class="topbar">
        <div class="d-flex align-items-center gap-2">
            <button class="btn btn-sm btn-outline-secondary" id="sidebarToggleBtn"
                    type="button" aria-label="Toggle sidebar" aria-controls="sidebarMenu"
                    aria-expanded="true" title="Toggle Sidebar">
                <i class="bi bi-chevron-left fs-5 sidebar-toggle-arrow" id="sidebarToggleIcon"></i>
            </button>
        </div>
        
        <div class="d-flex align-items-center gap-2 gap-sm-3">
            <?php if (
                $current_page === 'ipd_admission.php'
                && isset($total_beds, $available_beds, $occupied_beds)
            ): ?>
                <div class="ipd-header-bed-stats" aria-label="Live bed availability">
                    <div class="ipd-header-bed-stat total" title="Total Bed Capacity">
                        <div>
                            <span class="stat-label">TOTAL BED CAPACITY</span>
                            <span class="stat-value"><?= (int)$total_beds ?></span>
                        </div>
                    </div>
                    <div class="ipd-header-bed-stat available" title="Available Beds">
                        <div>
                            <span class="stat-label">AVAILABILITY</span>
                            <span class="stat-value"><?= (int)$available_beds ?></span>
                        </div>
                    </div>
                    <div class="ipd-header-bed-stat occupied" title="Occupied Beds">
                        <div>
                            <span class="stat-label">OCCUPIED</span>
                            <span class="stat-value"><?= (int)$occupied_beds ?></span>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <?php
                $header_login_name = trim((string)($_SESSION['fullname'] ?? ''));
                if ($header_login_name === '') {
                    $header_login_name = trim((string)($_SESSION['username'] ?? 'Admin'));
                }
                $header_org_name = trim((string)($_SESSION['org_name'] ?? ''));
            ?>
            <?php if (($_SESSION['login_source'] ?? '') === 'master' && (int)($_SESSION['role_id'] ?? 0) !== 1): ?>
                <!-- Superadmin-created Hospital Admin: show organization only. -->
                <?php if ($header_org_name !== ''): ?>
                    <div class="d-flex align-items-center gap-1 small text-dark" title="Organization">
                        <i class="bi bi-building text-primary"></i>
                        <span class="fw-semibold"><?= htmlspecialchars($header_org_name, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <!-- Tenant users: show login name, organization and allotted center. -->
                <div class="d-flex align-items-center gap-2" title="Logged-in user">
                    <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center" style="width: 32px; height: 32px; font-size: 0.9rem; flex: 0 0 32px;">
                        <i class="bi bi-person-badge"></i>
                    </div>
                    <span class="fw-bold small text-dark"><?= htmlspecialchars($header_login_name, ENT_QUOTES, 'UTF-8') ?></span>
                </div>

                <?php if ($header_org_name !== ''): ?>
                    <div class="vr my-1 text-muted" style="height: 20px;"></div>
                    <div class="d-flex align-items-center gap-1 small text-dark" title="Organization">
                        <i class="bi bi-building text-primary"></i>
                        <span class="fw-semibold"><?= htmlspecialchars($header_org_name, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                <?php endif; ?>

                <?php if ($header_center_name !== '' && strcasecmp($header_center_name, $header_org_name) !== 0): ?>
                    <div class="vr my-1 text-muted" style="height: 20px;"></div>
                    <div class="d-flex align-items-center gap-1 small text-dark" title="Assigned Center">
                        <i class="bi bi-geo-alt text-info"></i>
                        <span class="fw-semibold"><?= htmlspecialchars($header_center_name, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <div class="vr my-1 text-muted d-none d-sm-block" style="height: 20px;"></div>

            <a href="../logout.php" class="btn-logout" title="Logout">
                <i class="bi bi-box-arrow-right"></i> <span class="d-none d-sm-inline">Logout</span>
            </a>
        </div>
    </header>
    
    <main class="content">

<script>
document.addEventListener('DOMContentLoaded', function () {
    // Build hover labels for the slim desktop sidebar rail.
    document.querySelectorAll('#sidebarMenu > .sidebar-menu > li > .sidebar-link').forEach(function (link) {
        const label = link.querySelector('.link-inner span')?.textContent?.trim()
            || link.textContent.replace(/\s+/g, ' ').trim();
        if (label) link.setAttribute('data-tooltip', label);
    });

    // Queue tab direct hash handler (sidebar events are handled in layout_footer.php)
    if (window.location.hash === '#nav-queue') {
        const queueLink = document.getElementById('headerQueueDisplayLink');
        if (queueLink) queueLink.classList.add('active-child');

        const queueTab = document.querySelector('button[data-bs-target="#nav-queue"]');
        if (queueTab && typeof bootstrap !== 'undefined') {
            bootstrap.Tab.getOrCreateInstance(queueTab).show();
        }
    }
});
</script>


<script>
/*
 * Mini sidebar submenu fix:
 * When the sidebar is icon-only, clicking a parent icon expands the rail
 * and reveals its submenu instead of leaving the submenu hidden/closing it.
 */
document.addEventListener('click', function (event) {
    const parentButton = event.target.closest(
        '#sidebarMenu .sidebar-link[data-bs-toggle="collapse"], #sidebarMenu .nested-toggle-btn[data-bs-toggle="collapse"]'
    );
    if (!parentButton || !document.body.classList.contains('sidebar-collapsed') || window.innerWidth < 992) {
        return;
    }

    const targetSelector = parentButton.getAttribute('data-bs-target');
    const submenu = targetSelector ? document.querySelector(targetSelector) : null;
    const submenuAlreadyOpen = parentButton.getAttribute('aria-expanded') === 'true' ||
        (submenu && submenu.classList.contains('show'));

    // Reveal the full menu first; preserve the mini-sidebar preference for the next page load.
    document.body.classList.remove('sidebar-collapsed');
    try { sessionStorage.setItem('admin_sidebar_collapsed', '0'); } catch (e) {}
    const sbToggleBtn = document.getElementById('sidebarToggleBtn');
    if (sbToggleBtn) sbToggleBtn.setAttribute('aria-expanded', 'true');

    // If this submenu was already open, just reveal it; don't let Bootstrap
    // interpret the same click as a request to close it.
    if (submenuAlreadyOpen) {
        event.preventDefault();
        event.stopPropagation();
    }
}, true);
</script>
