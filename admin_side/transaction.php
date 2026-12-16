<?php
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com https://www.gstatic.com https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com https://fonts.googleapis.com; font-src 'self' https://cdnjs.cloudflare.com https://fonts.gstatic.com; img-src 'self' data:; connect-src 'self'; frame-ancestors 'self'; base-uri 'self';");
header("X-Content-Type-Options: nosniff");
header("X-Frame-Options: SAMEORIGIN");
header("Referrer-Policy: no-referrer-when-downgrade");

session_start();
require_once __DIR__ . '/../backends/config.php';

$conn = get_db_connection();


// Auth check
if (!isset($_SESSION['id'])) {
    header("Location: login.php");
    exit;
}

// Admin info
$stmt = $conn->prepare("SELECT username, gmail FROM admin_users WHERE id = ?");
$stmt->bind_param("i", $_SESSION['id']);
$stmt->execute();
$stmt->bind_result($username, $admin_email);

if ($stmt->fetch()) {
    $_SESSION['username'] = $username;
    $_SESSION['email'] = $admin_email;
}
$stmt->close();

// =====================================================
// HANDLE APPOINTMENT ACTIONS
// Same workflow as Dashboard Recent Appointments
// =====================================================

// -----------------------------------------------------
// ASSIGN AGENT
// Pending -> Confirmed
// -----------------------------------------------------


if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assign_agent'])) {

    $reservation_id = (int)($_POST['reservation_id'] ?? 0);
    $agent_id = (int)($_POST['agent_id'] ?? 0);

    if ($reservation_id > 0 && $agent_id > 0) {

        // 1. Get the selected agent's information.
        // Change "gmail" to "email" if that is your agents table column.
        $agent_stmt = $conn->prepare("
            SELECT username, gmail
            FROM agents
            WHERE id = ?
            LIMIT 1
        ");

        $agent_stmt->bind_param("i", $agent_id);
        $agent_stmt->execute();
        $agent_result = $agent_stmt->get_result();
        $agent = $agent_result->fetch_assoc();
        $agent_stmt->close();

        // 2. Get the reservation details.
        $reservation_stmt = $conn->prepare("
            SELECT fullname, email, phone, property,
                   created_at, meeting_type, payment_type
            FROM reservations
            WHERE id = ?
              AND status = 'Pending'
            LIMIT 1
        ");

        $reservation_stmt->bind_param("i", $reservation_id);
        $reservation_stmt->execute();
        $reservation_result = $reservation_stmt->get_result();
        $reservation = $reservation_result->fetch_assoc();
        $reservation_stmt->close();

        // 3. Assign the agent only if both records exist.
        if (
            $agent &&
            $reservation &&
            !empty($agent['gmail']) &&
            filter_var($agent['gmail'], FILTER_VALIDATE_EMAIL)
        ) {

            $update_stmt = $conn->prepare("
                UPDATE reservations
                SET agent_id = ?,
                    status = 'Confirmed'
                WHERE id = ?
                  AND status = 'Pending'
            ");

            $update_stmt->bind_param(
                "ii",
                $agent_id,
                $reservation_id
            );

            $update_stmt->execute();

            // Only send the email if this request actually assigned the agent.
            $assignment_success = ($update_stmt->affected_rows === 1);

            $update_stmt->close();

            if ($assignment_success) {

                // 4. Send the assignment email.
                try {

                    require_once __DIR__ . '/../PHPMailer/src/Exception.php';
                    require_once __DIR__ . '/../PHPMailer/src/PHPMailer.php';
                    require_once __DIR__ . '/../PHPMailer/src/SMTP.php';

                    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);

                    $mail->isSMTP();

                    // Use the SAME SMTP configuration as your working
                    // ITPH OTP/email system. Do not put credentials here
                    // unless you are using your existing secure config.
                    $mail->Host       = 'smtp.gmail.com';
                    $mail->SMTPAuth   = true;
                    $mail->Username   = 'itph934@gmail.com';
                    $mail->Password   = 'dwhk zvfx ucut wjpr';
                    $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
                    $mail->Port       = 587;

                    $mail->CharSet = 'UTF-8';

                    $mail->setFrom(
                        'itph934@gmail.com',
                        'ITPH Real Estate'
                    );

                    $mail->addAddress(
                        $agent['gmail'],
                        $agent['username']
                    );

                    $mail->isHTML(true);

                    $mail->Subject = "New Transaction Assigned - ITPH Reservation #"
                                   . $reservation_id;

                    // Escape database values before inserting into HTML.
                    $agent_name = htmlspecialchars(
                        $agent['username'],
                        ENT_QUOTES,
                        'UTF-8'
                    );

                    $client_name = htmlspecialchars(
                        $reservation['fullname'],
                        ENT_QUOTES,
                        'UTF-8'
                    );

                    $client_email = htmlspecialchars(
                        $reservation['email'],
                        ENT_QUOTES,
                        'UTF-8'
                    );

                    $client_phone = htmlspecialchars(
                        $reservation['phone'] ?? 'Not provided',
                        ENT_QUOTES,
                        'UTF-8'
                    );

                    $property = htmlspecialchars(
                        $reservation['property'],
                        ENT_QUOTES,
                        'UTF-8'
                    );

                    $meeting_type = htmlspecialchars(
                        $reservation['meeting_type'] ?? 'Not specified',
                        ENT_QUOTES,
                        'UTF-8'
                    );

                    $payment_type = htmlspecialchars(
                        $reservation['payment_type'] ?? 'Not specified',
                        ENT_QUOTES,
                        'UTF-8'
                    );

                    $booking_date = htmlspecialchars(
                        $reservation['created_at'] ?? 'Not available',
                        ENT_QUOTES,
                        'UTF-8'
                    );

                    $mail->Body = "
                        <div style='font-family:Arial,sans-serif;
                                    max-width:600px;margin:auto;
                                    color:#263238;'>

                            <h2 style='color:#bfa158;'>
                                ITPH Transaction Assignment
                            </h2>

                            <p>Hello <strong>{$agent_name}</strong>,</p>

                            <p>
                                You have been assigned to handle a new
                                customer reservation through
                                Iloilo Top Property Homes (ITPH).
                            </p>

                            <div style='background:#f6f6f0;
                                        padding:18px;border-radius:8px;'>

                                <h3>Transaction Details</h3>

                                <p><strong>Reservation ID:</strong>
                                    #{$reservation_id}</p>

                                <p><strong>Customer:</strong>
                                    {$client_name}</p>

                                <p><strong>Customer Email:</strong>
                                    {$client_email}</p>

                                <p><strong>Contact Number:</strong>
                                    {$client_phone}</p>

                                <p><strong>Property:</strong>
                                    {$property}</p>

                                <p><strong>Meeting Type:</strong>
                                    {$meeting_type}</p>

                                <p><strong>Payment Type:</strong>
                                    {$payment_type}</p>

                                <p><strong>Booking Submitted:</strong>
                                    {$booking_date}</p>

                                <p><strong>Status:</strong>
                                    Confirmed - Agent Assigned
                                </p>
                            </div>

                            <p>
                                Please log in to your ITPH agent account
                                to review the reservation and coordinate
                                with the customer.
                            </p>

                            <p>
                                Thank you,<br>
                                <strong>ITPH Administration</strong>
                            </p>
                        </div>
                    ";

                    $mail->AltBody =
                        "Hello {$agent['username']},\n\n"
                        . "You have been assigned reservation #{$reservation_id}.\n"
                        . "Customer: {$reservation['fullname']}\n"
                        . "Property: {$reservation['property']}\n"
                        . "Payment type: {$reservation['payment_type']}\n"
                        . "Please log in to your ITPH agent account to review it.";

                    $mail->send();

                    $_SESSION['assignment_message'] =
                        "Agent assigned successfully. Notification email sent.";

                } catch (\Throwable $e) {

                    // The database assignment remains successful even
                    // if the email server fails.
                    error_log(
                        "ITPH agent assignment email failed for reservation "
                        . $reservation_id . ": " . $e->getMessage()
                    );

                    $_SESSION['assignment_message'] =
                        "Agent assigned successfully, but the notification email could not be sent.";
                }

            } else {
                $_SESSION['assignment_message'] =
                    "Assignment was not completed. The reservation may no longer be Pending.";
            }

        } else {
            $_SESSION['assignment_message'] =
                "Agent or pending reservation not found, or the agent email is invalid.";
        }

    } else {
        $_SESSION['assignment_message'] =
            "Please select a valid agent and reservation.";
    }

    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}




// -----------------------------------------------------
// CLOSE DEAL
// Waiting Admin Approval -> Done
// -----------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['approve_done'])) {

    $reservation_id = (int)($_POST['reservation_id'] ?? 0);

    if ($reservation_id > 0) {

        $stmt = $conn->prepare("
            UPDATE reservations
            SET status = 'Done'
            WHERE id = ?
              AND status = 'Waiting Admin Approval'
        ");

        if ($stmt) {

            $stmt->bind_param(
                "i",
                $reservation_id
            );

            $stmt->execute();
            $stmt->close();
        }
    }

    header("Location: " . $_SERVER['PHP_SELF']);
    exit;
}


// =====================================================
// FETCH RECENT APPOINTMENTS
// Include ALL statuses for Recent / Completed tabs
// =====================================================

$stmt = $conn->prepare("
    SELECT
        r.id,
        r.fullname,
        r.email,
        r.phone,
        r.property,
        r.created_at,
        r.meeting_type,
        r.payment_type,
        r.status,
        r.agent_id,
        r.requirements_file,
        r.notification_sent,
        a.username AS agent_name
    FROM reservations r
    LEFT JOIN agents a
        ON r.agent_id = a.id
    ORDER BY r.created_at DESC
    LIMIT 50
");

$stmt->execute();
$recent_appointments = $stmt->get_result();


// =====================================================
// AVAILABLE AGENTS
// Same as Dashboard
// =====================================================

$agents_stmt = $conn->prepare("
    SELECT id, username
    FROM agents
    ORDER BY username ASC
");

$agents_stmt->execute();

$agents_result = $agents_stmt->get_result();

$available_agents = [];

while ($agent = $agents_result->fetch_assoc()) {
    $available_agents[] = $agent;
}

$agents_stmt->close();

// Helper functions
function isActive($filename) {
    return basename($_SERVER['PHP_SELF']) === $filename ? 'active' : '';
}

function isDropdownActive($filenames) {
    foreach ($filenames as $filename) {
        if (basename($_SERVER['PHP_SELF']) === $filename) {
            return 'open';
        }
    }
    return '';
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Recent Appointments — ITPH Admin</title>

<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<style>
/* =====================================================
   APPOINTMENT BADGES
===================================================== */

.badge {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 6px 10px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: 600;
    white-space: nowrap;
}

.badge-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    display: inline-block;
}

.badge-pending {
    background: rgba(245, 158, 11, .15);
    color: #f59e0b;
    border: 1px solid rgba(245, 158, 11, .25);
}

.badge-confirmed {
    background: rgba(59, 130, 246, .15);
    color: #60a5fa;
    border: 1px solid rgba(59, 130, 246, .25);
}

.badge-waiting {
    background: rgba(168, 85, 247, .15);
    color: #c084fc;
    border: 1px solid rgba(168, 85, 247, .25);
}

.badge-done {
    background: rgba(34, 197, 94, .15);
    color: #22c55e;
    border: 1px solid rgba(34, 197, 94, .25);
}


/* =====================================================
   TABS
===================================================== */

.tabs {
    display: flex;
    gap: 8px;
    margin-bottom: 20px;
    border-bottom: 1px solid var(--border);
}

.tab {
    background: transparent;
    border: none;
    color: var(--text-secondary);
    padding: 10px 16px;
    font-family: inherit;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
    border-bottom: 2px solid transparent;
    transition: .2s;
}

.tab:hover {
    color: var(--text-primary);
}

.tab.active {
    color: var(--accent);
    border-bottom-color: var(--accent);
}


/* =====================================================
   AGENT ASSIGNMENT
===================================================== */

.actions-cell {
    white-space: nowrap;
}

.assign-agent-form {
    display: flex;
    align-items: center;
    gap: 6px;
}

.agent-select {
    min-width: 130px;
    padding: 7px 9px;
    border-radius: 7px;
    border: 1px solid var(--border);
    background: var(--bg);
    color: var(--text-primary);
    font-family: inherit;
    font-size: 12px;
}

.agent-select:focus {
    outline: none;
    border-color: var(--accent);
}

.assign-btn {
    white-space: nowrap;
}


/* =====================================================
   ASSIGNED AGENT
===================================================== */

.assigned-info {
    display: flex;
    flex-direction: column;
    gap: 3px;
}

.assigned-label {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    color: #60a5fa;
    font-size: 12px;
    font-weight: 600;
}

.assigned-info small {
    color: var(--text-muted);
    font-size: 11px;
}

.assigned-label.completed {
    color: var(--success);
}


/* =====================================================
   WAITING ADMIN APPROVAL
===================================================== */

.approval-action {
    display: flex;
    align-items: center;
    gap: 12px;
}

.approval-info {
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.approval-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    color: #c084fc;
    font-size: 12px;
    font-weight: 600;
}

.approval-info small {
    color: var(--text-muted);
    font-size: 11px;
}


/* =====================================================
   SMALL BUTTON
===================================================== */

.btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    border: none;
    cursor: pointer;
    text-decoration: none;
    font-family: inherit;
}

.btn-primary {
    background: var(--accent);
    color: #fff;
}

.btn-success {
    background: var(--success);
    color: #fff;
}

.btn-sm {
    padding: 7px 10px;
    border-radius: 7px;
    font-size: 12px;
    font-weight: 600;
}

.btn:hover {
    opacity: .9;
}
:root {
    --bg: #0f172a;
    --bg-card: #1e293b;
    --bg-hover: #334155;
    --border: #334155;
    --text-primary: #f1f5f9;
    --text-secondary: #94a3b8;
    --text-muted: #64748b;
    --accent: #3b82f6;
    --accent-light: rgba(59, 130, 246, 0.15);
    --success: #22c55e;
    --danger: #ef4444;
    --warning: #f59e0b;
    --radius: 12px;
    --radius-sm: 8px;
    --shadow: 0 4px 6px -1px rgba(0,0,0,.3);
    --shadow-lg: 0 10px 15px -3px rgba(0,0,0,.4);
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: 'Inter', sans-serif;
    background: var(--bg);
    color: var(--text-primary);
    line-height: 1.6;
}

/* LAYOUT */

.dashboard {
    display: flex;
    min-height: 100vh;
}

/* SIDEBAR */

.sidebar {
    width: 260px;
    background: var(--bg-card);
    border-right: 1px solid var(--border);
    position: fixed;
    top: 0;
    left: 0;
    height: 100vh;
    overflow-y: auto;
    z-index: 100;
    transition: transform .3s ease;
}

.sidebar-header {
    padding: 24px 20px;
    border-bottom: 1px solid var(--border);
}

.logo {
    display: flex;
    align-items: center;
    gap: 12px;
    text-decoration: none;
    color: inherit;
}

.logo-icon {
    width: 40px;
    height: 40px;
    border-radius: var(--radius-sm);
    background: linear-gradient(135deg, var(--accent), #60a5fa);
    display: flex;
    align-items: center;
    justify-content: center;
    color: #fff;
}

.logo-text {
    font-size: 18px;
    font-weight: 700;
}

.logo-text span {
    color: var(--accent);
}

.logo-sub {
    font-size: 11px;
    color: var(--text-muted);
}

.sidebar-nav {
    padding: 16px 12px;
}

.nav-section {
    padding: 16px;
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: .5px;
    color: var(--text-muted);
    font-weight: 600;
}

.nav-link {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 16px;
    margin-bottom: 4px;
    border-radius: var(--radius-sm);
    text-decoration: none;
    color: var(--text-secondary);
    transition: .2s;
    font-size: 14px;
    font-weight: 500;
    background: none;
    border: none;
    width: 100%;
    cursor: pointer;
    font-family: inherit;
}

.nav-link:hover {
    background: var(--accent-light);
    color: var(--text-primary);
}

.nav-link.active {
    background: var(--accent-light);
    color: var(--accent);
}

.nav-link.logout {
    color: var(--danger);
}

.nav-link.logout:hover {
    background: rgba(239, 68, 68, .1);
}

.nav-link i {
    width: 20px;
    text-align: center;
}

.nav-link i.dropdown-arrow {
    width: auto;
    margin-left: auto;
    font-size: 12px;
    transition: transform .3s ease;
}

/* DROPDOWN */

.nav-dropdown {
    margin-bottom: 4px;
}

.nav-dropdown.open > .nav-link i.dropdown-arrow {
    transform: rotate(180deg);
}

.dropdown-menu {
    display: none;
    padding: 4px 0 4px 48px;
}

.nav-dropdown.open .dropdown-menu {
    display: block;
}

.dropdown-item {
    display: block;
    padding: 10px 16px;
    border-radius: var(--radius-sm);
    text-decoration: none;
    color: var(--text-secondary);
    font-size: 13px;
    font-weight: 500;
    transition: .2s;
    margin-bottom: 4px;
}

.dropdown-item:hover {
    background: var(--accent-light);
    color: var(--text-primary);
}

.dropdown-item.active {
    background: var(--accent-light);
    color: var(--accent);
}

/* SIDEBAR OVERLAY */

.sidebar-overlay {
    display: none;
    position: fixed;
    top: 0;
    left: 0;
    right: 0;
    bottom: 0;
    background: rgba(0,0,0,.5);
    z-index: 99;
}

.sidebar-overlay.active {
    display: block;
}

/* MAIN */

.main-content {
    flex: 1;
    margin-left: 260px;
    min-height: 100vh;
}

/* TOPBAR */

.topbar {
    height: 64px;
    background: var(--bg-card);
    border-bottom: 1px solid var(--border);
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 24px;
    position: sticky;
    top: 0;
    z-index: 50;
}

.topbar-left {
    display: flex;
    align-items: center;
    gap: 16px;
}

.menu-toggle {
    display: none;
    background: none;
    border: none;
    color: var(--text-secondary);
    font-size: 20px;
    cursor: pointer;
    padding: 8px;
}

.page-title {
    font-size: 20px;
    font-weight: 600;
}

.breadcrumb {
    font-size: 13px;
    color: var(--text-muted);
}

.topbar-right {
    display: flex;
    align-items: center;
    gap: 16px;
}

.user-menu {
    display: flex;
    align-items: center;
    gap: 12px;
}

.user-info {
    text-align: right;
}

.user-name {
    font-size: 14px;
    font-weight: 600;
}

.user-role {
    font-size: 12px;
    color: var(--text-muted);
}

.user-avatar {
    width: 36px;
    height: 36px;
    border-radius: 50%;
    background: linear-gradient(135deg, var(--accent), #60a5fa);
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: 600;
    color: #fff;
}

/* CONTENT */

.content {
    padding: 24px;
    max-width: 1400px;
}

/* HERO */

.page-hero {
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: var(--radius);
    padding: 28px 24px;
    margin-bottom: 24px;
    position: relative;
    overflow: hidden;
}

.page-hero::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 3px;
    background: linear-gradient(90deg, var(--accent), #60a5fa);
}

.hero-eyebrow {
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: 2px;
    color: var(--accent);
    margin-bottom: 8px;
    font-weight: 600;
}

.hero-title {
    font-size: 24px;
    font-weight: 700;
    margin-bottom: 6px;
}

.hero-desc {
    font-size: 14px;
    color: var(--text-secondary);
}

/* CARD */

.card {
    background: var(--bg-card);
    border: 1px solid var(--border);
    border-radius: var(--radius);
    overflow: hidden;
}

.card-header {
    padding: 20px 24px;
    border-bottom: 1px solid var(--border);
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.card-title {
    font-size: 18px;
    font-weight: 600;
}

.card-body {
    padding: 24px;
}

/* TABLE */

.table-responsive {
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
}

table {
    width: 100%;
    border-collapse: collapse;
    font-size: 14px;
    min-width: 800px;
}

thead th {
    text-align: left;
    padding: 14px 16px;
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: .5px;
    color: var(--text-muted);
    font-weight: 600;
    border-bottom: 1px solid var(--border);
    white-space: nowrap;
}

tbody td {
    padding: 14px 16px;
    border-bottom: 1px solid var(--border);
    color: var(--text-secondary);
    vertical-align: middle;
}

tbody tr:hover {
    background: rgba(51, 65, 85, 0.3);
}

tbody tr:hover td {
    color: var(--text-primary);
}

tbody tr:last-child td {
    border-bottom: none;
}

/* STATUS BADGE */

.status-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: 600;
}

.status-done {
    background: rgba(34, 197, 94, 0.15);
    color: var(--success);
    border: 1px solid rgba(34, 197, 94, 0.3);
}

/* EMPTY STATE */

.empty-state {
    text-align: center;
    padding: 60px 20px;
    color: var(--text-muted);
}

.empty-icon {
    font-size: 48px;
    margin-bottom: 16px;
    display: block;
    opacity: 0.5;
}

.empty-state p {
    font-size: 16px;
}

/* RESPONSIVE */

@media(max-width: 768px) {

    .sidebar {
        transform: translateX(-100%);
    }

    .sidebar.open {
        transform: translateX(0);
    }

    .main-content {
        margin-left: 0;
    }

    .menu-toggle {
        display: block;
    }

    .content {
        padding: 16px;
    }

    .user-info {
        display: none;
    }

    table {
        min-width: 700px;
    }
}

</style>
</head>

<body>

<div class="dashboard">

    <!-- SIDEBAR OVERLAY -->
    <div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleSidebar()"></div>

    <!-- SIDEBAR -->
    <aside class="sidebar" id="sidebar">

        <div class="sidebar-header">
            <a href="../admin_side/index.php" class="logo">
                <div class="logo-icon">
                    <i class="fa-solid fa-building"></i>
                </div>
                <div>
                    <div class="logo-text">ITPH <span>Admin</span></div>
                    <div class="logo-sub">Real Estate Management</div>
                </div>
            </a>
        </div>

        <nav class="sidebar-nav">

            <div class="nav-section">Main</div>

            <a href="../admin_side/index.php" class="nav-link <?= isActive('index.php') ?>">
                <i class="fa-solid fa-chart-line"></i>
                <span>Dashboard</span>
            </a>

            <a href="../admin_side/ad_account.php" class="nav-link <?= isActive('ad_account.php') ?>">
                <i class="fa-solid fa-user-cog"></i>
                <span>My Account</span>
            </a>

            <div class="nav-section">Management</div>

            <div class="nav-dropdown <?= isDropdownActive(['customer_ban.php', 'customer_appointments.php']) ?>">
                <button class="nav-link" onclick="toggleDropdown(this)">
                    <i class="fa-solid fa-users"></i>
                    <span>Manage Customers</span>
                    <i class="fa-solid fa-chevron-down dropdown-arrow"></i>
                </button>
                <div class="dropdown-menu">
                    <a href="../admin_side/customer_ban.php" class="dropdown-item <?= isActive('customer_ban.php') ?>">
                        Ban / Unban
                    </a>
                    <a href="../admin_side/customer_appointments.php" class="dropdown-item <?= isActive('customer_appointments.php') ?>">
                        Appointments History
                    </a>
                </div>
            </div>

            <div class="nav-dropdown <?= isDropdownActive(['add-property.php', 'update_properties.php']) ?>">
                <button class="nav-link" onclick="toggleDropdown(this)">
                    <i class="fa-solid fa-house"></i>
                    <span>Properties</span>
                    <i class="fa-solid fa-chevron-down dropdown-arrow"></i>
                </button>
                <div class="dropdown-menu">
                    <a href="../backends/add-property.php" class="dropdown-item <?= isActive('add-property.php') ?>">
                        Add Property
                    </a>
                    <a href="../admin_side/update_properties.php" class="dropdown-item <?= isActive('update_properties.php') ?>">
                        Update Property
                    </a>
                </div>
            </div>

            <a href="../admin_side/admin_blog_management.php" class="nav-link <?= isActive('admin_blog_management.php') ?>">
                <i class="fa-solid fa-newspaper"></i>
                <span>Blog & News</span>
            </a>

            <a href="../admin_side/transaction.php" class="nav-link <?= isActive('transaction.php') ?>">
                <i class="fa-solid fa-money-bill-transfer"></i>
                <span>Transactions</span>
            </a>

            <a href="../admin_side/admin_message.php" class="nav-link <?= isActive('admin_message.php') ?>">
                <i class="fa-solid fa-envelope"></i>
                <span>Messages</span>
            </a>

            <a href="../admin_side/manage_agent.php" class="nav-link <?= isActive('manage_agent.php') ?>">
                <i class="fa-solid fa-user-tie"></i>
                <span>Manage Agents</span>
            </a>

            <div class="nav-section">System</div>

            <a href="../admin_side/audit_log.php" class="nav-link <?= isActive('audit_log.php') ?>">
                <i class="fa-solid fa-shield-halved"></i>
                <span>Audit Log</span>
            </a>

            <a href="logout.php" class="nav-link logout">
                <i class="fa-solid fa-right-from-bracket"></i>
                <span>Logout</span>
            </a>

        </nav>

    </aside>

    <!-- MAIN -->
    <main class="main-content">

        <!-- TOPBAR -->
        <header class="topbar">

            <div class="topbar-left">
                <button class="menu-toggle" onclick="toggleSidebar()">
                    <i class="fa-solid fa-bars"></i>
                </button>
                <div>
                <div class="page-title">Recent Appointments</div>
<div class="breadcrumb">Home / Reservations / Recent Appointments</div>
                </div>
            </div>

            <div class="topbar-right">
                <div class="user-menu">
                    <div class="user-info">
                        <div class="user-name"><?= htmlspecialchars($_SESSION['username']) ?></div>
                        <div class="user-role">Administrator</div>
                    </div>
                    <div class="user-avatar">
                        <?= strtoupper(substr($_SESSION['username'], 0, 1)) ?>
                    </div>
                </div>
            </div>

        </header>

        <!-- CONTENT -->
        <div class="content">

            <!-- HERO -->
            <div class="page-hero">
    <div class="hero-eyebrow">Reservations</div>
    <div class="hero-title">Recent Appointments</div>
    <div class="hero-desc">
        Manage recent customer appointments, agent assignments,
        requirements, and appointment status.
    </div>
</div>
      
<!-- =====================================================
     RECENT APPOINTMENTS CARD
===================================================== -->

<div class="card">

    <div class="card-header">

        <div>
            <div class="card-title">
                Recent Appointments
            </div>

            <div style="
                color:var(--text-secondary);
                font-size:13px;
                margin-top:4px;
            ">
                Latest booking activity
            </div>
        </div>

    </div>


    <div class="card-body">

        <!-- =================================================
             TABS
        ================================================== -->

        <div class="tabs">

            <button
                class="tab active"
                onclick="switchTab('recent', this)"
            >
                Recent
            </button>

            <button
                class="tab"
                onclick="switchTab('done', this)"
            >
                Completed
            </button>

        </div>


        <!-- =================================================
             TABLE
        ================================================== -->

        <div class="table-responsive">

            <table>

                <thead>

                    <tr>

                        <th>Client</th>

                        <th>Property</th>

                        <th>Date</th>

                        <th>Status</th>

                        <th>Requirements</th>

                        <th>Actions</th>

                    </tr>

                </thead>


                <tbody id="reservationTable">

                <?php

                $appointmentCount = 0;

                if (
                    $recent_appointments &&
                    $recent_appointments->num_rows > 0
                ):

                    while (
                        $row =
                        $recent_appointments->fetch_assoc()
                    ):

                        $appointmentCount++;


                        /* =====================================
                           STATUS BADGE
                        ====================================== */

                        $status_class = match (
                            $row['status']
                        ) {

                            'Confirmed'
                                => 'badge-confirmed',

                            'Waiting Admin Approval'
                                => 'badge-waiting',

                            'Done'
                                => 'badge-done',

                            default
                                => 'badge-pending'
                        };


                        $status_color = match (
                            $row['status']
                        ) {

                            'Confirmed'
                                => 'blue',

                            'Waiting Admin Approval'
                                => 'purple',

                            'Done'
                                => 'green',

                            default
                                => 'amber'
                        };

                ?>

                    <tr
                        data-status="<?= htmlspecialchars(
                            $row['status']
                        ) ?>"
                    >


                        <!-- =================================
                             CLIENT
                        ================================== -->

                        <td>

                            <div
                                class="td-name"
                                style="
                                    font-weight:600;
                                    color:var(--text-primary);
                                "
                            >

                                <?= htmlspecialchars(
                                    $row['fullname']
                                    ?? 'Unknown Client'
                                ) ?>

                            </div>


                            <div
                                class="td-email"
                                style="
                                    font-size:12px;
                                    color:var(--text-muted);
                                    margin-top:3px;
                                "
                            >

                                <?= htmlspecialchars(
                                    $row['email']
                                    ?? 'N/A'
                                ) ?>

                            </div>

                        </td>


                        <!-- =================================
                             PROPERTY
                        ================================== -->

                        <td>

                            <div style="
                                font-weight:500;
                                color:var(--text-primary);
                            ">

                                <?= htmlspecialchars(
                                    $row['property']
                                    ?? '-'
                                ) ?>

                            </div>


                            <?php if (
                                !empty($row['meeting_type'])
                            ): ?>

                                <div style="
                                    font-size:12px;
                                    color:var(--text-muted);
                                    margin-top:3px;
                                ">

                                    <?= htmlspecialchars(
                                        $row['meeting_type']
                                    ) ?>

                                </div>

                            <?php endif; ?>

                        </td>


                        <!-- =================================
                             DATE
                        ================================== -->

                        <td>

                            <?= htmlspecialchars(
                                $row['created_at']
                                ?? 'N/A'
                            ) ?>

                        </td>


                        <!-- =================================
                             STATUS
                        ================================== -->

                        <td>

                            <span
                                class="badge <?= $status_class ?>"
                            >

                                <span
                                    class="badge-dot"
                                    style="
                                        background:
                                        var(--<?= $status_color ?>)
                                    "
                                ></span>

                                <?= htmlspecialchars(
                                    $row['status']
                                    ?? 'Pending'
                                ) ?>

                            </span>

                        </td>


                        <!-- =================================
                             REQUIREMENTS
                        ================================== -->

                        <td>

                            <?php if (
                                $row['payment_type']
                                === 'Installment'
                                &&
                                !empty(
                                    $row['requirements_file']
                                )
                            ): ?>

                                <a
                                    href="/../uploads/requirements/<?= htmlspecialchars(
                                        $row['requirements_file']
                                    ) ?>"
                                    target="_blank"
                                    class="btn btn-primary btn-sm"
                                >

                                    <i
                                        class="fa-solid fa-file"
                                    ></i>

                                    View Requirements

                                </a>


                            <?php elseif (
                                $row['payment_type']
                                === 'Installment'
                            ): ?>

                                <span>
                                    No requirements uploaded
                                </span>


                            <?php else: ?>

                                <span>
                                    Not Required
                                </span>

                            <?php endif; ?>

                        </td>


                        <!-- =================================
                             ACTIONS
                        ================================== -->

                        <td class="actions-cell">


                            <?php if (
                                $row['status']
                                === 'Pending'
                            ): ?>


                                <!-- =========================
                                     ASSIGN AGENT
                                ========================== -->

                                <form
                                    method="POST"
                                    class="assign-agent-form"
                                >

                                    <input
                                        type="hidden"
                                        name="reservation_id"
                                        value="<?= (int)$row['id'] ?>"
                                    >


                                    <select
                                        name="agent_id"
                                        class="agent-select"
                                        required
                                    >

                                        <option value="">
                                            Select Agent
                                        </option>


                                        <?php foreach (
                                            $available_agents
                                            as $agent
                                        ): ?>

                                            <option
                                                value="<?= (int)$agent['id'] ?>"
                                            >

                                                <?= htmlspecialchars(
                                                    $agent['username']
                                                ) ?>

                                            </option>

                                        <?php endforeach; ?>

                                    </select>


                                    <button
                                        type="submit"
                                        name="assign_agent"
                                        class="btn btn-primary btn-sm assign-btn"
                                    >

                                        <i
                                            class="fa-solid fa-user-plus"
                                        ></i>

                                        Assign

                                    </button>

                                </form>


                            <?php elseif (
                                $row['status']
                                === 'Confirmed'
                            ): ?>


                                <!-- =========================
                                     ASSIGNED AGENT
                                ========================== -->

                                <?php

                                $assigned_agent_name =
                                    'Agent';


                                if (
                                    !empty(
                                        $row['agent_id']
                                    )
                                ) {

                                    $agent_stmt =
                                        $conn->prepare("
                                            SELECT username
                                            FROM agents
                                            WHERE id = ?
                                            LIMIT 1
                                        ");


                                    if ($agent_stmt) {

                                        $agent_stmt->bind_param(
                                            "i",
                                            $row['agent_id']
                                        );

                                        $agent_stmt->execute();

                                        $agent_result =
                                            $agent_stmt
                                            ->get_result();


                                        if (
                                            $agent_result
                                            ->num_rows > 0
                                        ) {

                                            $agent_data =
                                                $agent_result
                                                ->fetch_assoc();

                                            $assigned_agent_name =
                                                $agent_data[
                                                    'username'
                                                ];
                                        }


                                        $agent_stmt->close();
                                    }
                                }

                                ?>


                                <div class="assigned-info">

                                    <span
                                        class="assigned-label"
                                    >

                                        <i
                                            class="fa-solid fa-user-check"
                                        ></i>

                                        Assigned

                                    </span>


                                    <small>

                                        <?= htmlspecialchars(
                                            $assigned_agent_name
                                        ) ?>

                                    </small>

                                </div>


                            <?php elseif (
                                $row['status']
                                === 'Waiting Admin Approval'
                            ): ?>


                                <!-- =========================
                                     WAITING ADMIN APPROVAL
                                ========================== -->

                                <div
                                    class="approval-action"
                                >

                                    <div
                                        class="approval-info"
                                    >

                                        <span
                                            class="approval-badge"
                                        >

                                            <i
                                                class="fa-solid fa-clock"
                                            ></i>

                                            Waiting for Admin

                                        </span>


                                        <?php if (
                                            !empty(
                                                $row['payment_type']
                                            )
                                        ): ?>

                                            <small>

                                                Payment:

                                                <strong>

                                                    <?= htmlspecialchars(
                                                        $row[
                                                            'payment_type'
                                                        ]
                                                    ) ?>

                                                </strong>

                                            </small>

                                        <?php endif; ?>

                                    </div>


                                    <!-- =================
                                         CLOSE DEAL
                                    ================== -->

                                    <form method="POST">

                                        <input
                                            type="hidden"
                                            name="reservation_id"
                                            value="<?= (int)$row['id'] ?>"
                                        >


                                        <button
                                            type="submit"
                                            name="approve_done"
                                            class="btn btn-success btn-sm"
                                            onclick="
                                                return confirm(
                                                    'Are you sure you want to close this deal?'
                                                );
                                            "
                                        >

                                            <i
                                                class="fa-solid fa-check-double"
                                            ></i>

                                            Close Deal

                                        </button>

                                    </form>

                                </div>


                            <?php elseif (
                                $row['status']
                                === 'Done'
                            ): ?>


                                <!-- =========================
                                     COMPLETED
                                ========================== -->

                                <span
                                    class="assigned-label completed"
                                >

                                    <i
                                        class="fa-solid fa-check"
                                    ></i>

                                    Completed

                                </span>


                            <?php endif; ?>


                        </td>

                    </tr>


                <?php

                    endwhile;

                else:

                ?>

                    <tr>

                        <td colspan="6">

                            <div class="empty-state">

                                <span class="empty-icon">

                                    <i
                                        class="fa-solid fa-calendar-check"
                                    ></i>

                                </span>

                                <p>
                                    No Appointments found
                                </p>

                            </div>

                        </td>

                    </tr>

                <?php endif; ?>


                </tbody>

            </table>

        </div>

    </div>

</div>
```


                </div>
            </div>

        </div>
    </main>
</div>

<script>
function toggleSidebar() {
    document.getElementById('sidebar').classList.toggle('open');
    document.getElementById('sidebarOverlay').classList.toggle('active');
}

function toggleDropdown(btn) {
    const dropdown = btn.parentElement;
    dropdown.classList.toggle('open');
}
</script>

</body>
</html>