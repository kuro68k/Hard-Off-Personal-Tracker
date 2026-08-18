<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Set charset header FIRST before any other output manipulation
header('Content-Type: text/html; charset=utf-8');

// Set default charset for PHP string functions
ini_set('default_charset', 'UTF-8');

require_once 'includes/auth.php';
require_login();  // Ensure admin is logged in

function file_get_contents_utf8($fn) {
     $content = file_get_contents($fn);
      return mb_convert_encoding($content, 'UTF-8',
          mb_detect_encoding($content, 'UTF-8, ISO-8859-1', true));
}

function clean_csv($fileTmpPath) {
    // Open the file and clean BOM
    $content = file_get_contents_utf8($fileTmpPath);
    
    // Remove BOM (Byte Order Mark)
    if (substr($content, 0, 3) === "\xEF\xBB\xBF") {
        $content = substr($content, 3);
    }
    
    // Return the cleaned content
    return $content;
}

// Handle confirm/reject of preview
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'confirm' && isset($_SESSION['pending_csv'])) {
        // Process the CSV with confirmation
        require_once 'process_csv.php';
        $csv = json_decode($_SESSION['pending_csv'], true);
        process_csv($csv, true);  // confirmed = true
        
        echo '<div style="padding: 20px; background-color: #d4edda; border: 1px solid #c3e6cb; border-radius: 4px; margin: 20px 0;">';
        echo '<h2>✓ CSV Import Completed Successfully</h2>';
        echo '<p>All changes have been applied to the database.</p>';
        echo '<a href="upload_csv.php" style="display: inline-block; margin-top: 10px; padding: 8px 16px; background-color: #28a745; color: white; text-decoration: none; border-radius: 4px;">Import Another CSV</a>';
        echo '</div>';
        
        unset($_SESSION['pending_csv']);
        exit;
    } elseif ($_POST['action'] === 'reject') {
        unset($_SESSION['pending_csv']);
        header('Location: upload_csv.php');
        exit;
    }
}

// Handle file upload
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['csv_file']) && $_FILES['csv_file']['error'] === UPLOAD_ERR_OK) {
    $fileTmpPath = $_FILES['csv_file']['tmp_name'];
    $fileType = $_FILES['csv_file']['type'];
    
    // Validate the file type (CSV)
    if ($fileType !== 'text/csv' && pathinfo($_FILES['csv_file']['name'], PATHINFO_EXTENSION) !== 'csv') {
        die('Invalid file type. Please upload a CSV file.');
    }

    // Parse the CSV
    $csvContent = clean_csv($fileTmpPath);
    $csv = array_map('str_getcsv', explode("\n", $csvContent));
    
    // Get preview
    require_once 'process_csv.php';
    $preview = preview_csv($csv);
    
    // Store CSV in session for confirmation
    $_SESSION['pending_csv'] = json_encode($csv);
    $show_preview = true;
}

$show_preview = isset($show_preview) ? $show_preview : false;
?>

<!DOCTYPE html>
<html>
<head>
    <title>Upload CSV - HOPT</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            max-width: 1200px;
            margin: 0 auto;
            padding: 20px;
            background-color: #f5f5f5;
        }
        h1, h2 {
            color: #333;
        }
        .upload-form {
            background: white;
            padding: 20px;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
            margin-bottom: 20px;
        }
        .upload-form input[type="file"] {
            padding: 8px;
            margin: 10px 0;
        }
        .upload-form button {
            padding: 10px 20px;
            background-color: #007bff;
            color: white;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-size: 16px;
        }
        .upload-form button:hover {
            background-color: #0056b3;
        }
        
        .preview-section {
            background: white;
            padding: 20px;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
            margin-bottom: 20px;
        }
        
        .preview-summary {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            margin-bottom: 20px;
        }
        
        .summary-card {
            padding: 15px;
            border-radius: 4px;
            text-align: center;
        }
        
        .summary-card h3 {
            margin: 0 0 10px 0;
            font-size: 14px;
            color: #666;
        }
        
        .summary-card .count {
            font-size: 32px;
            font-weight: bold;
        }
        
        .card-add { background-color: #d4edda; color: #155724; }
        .card-update { background-color: #cce5ff; color: #004085; }
        .card-close { background-color: #fff3cd; color: #856404; }
        .card-error { background-color: #f8d7da; color: #721c24; }
        
        table {
            width: 100%;
            border-collapse: collapse;
            margin: 20px 0;
        }
        
        table thead {
            background-color: #f8f9fa;
        }
        
        table th, table td {
            padding: 12px;
            text-align: left;
            border-bottom: 1px solid #ddd;
        }
        
        table th {
            font-weight: bold;
            color: #333;
        }
        
        table tbody tr:hover {
            background-color: #f5f5f5;
        }
        
        .action-buttons {
            display: flex;
            gap: 10px;
            margin-top: 20px;
        }
        
        .btn-confirm {
            padding: 12px 24px;
            background-color: #28a745;
            color: white;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-size: 16px;
            font-weight: bold;
        }
        
        .btn-confirm:hover {
            background-color: #218838;
        }
        
        .btn-reject {
            padding: 12px 24px;
            background-color: #dc3545;
            color: white;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-size: 16px;
            font-weight: bold;
        }
        
        .btn-reject:hover {
            background-color: #c82333;
        }
        
        .hidden {
            display: none;
        }
    </style>
</head>
<body>
    <h1>Upload Store CSV</h1>
    
    <?php if (!$show_preview): ?>
        <div class="upload-form">
            <form action="upload_csv.php" method="POST" enctype="multipart/form-data">
                <label for="csv_file">Select CSV File:</label><br>
                <input type="file" id="csv_file" name="csv_file" accept=".csv" required>
                <button type="submit">Upload & Preview</button>
            </form>
        </div>
    <?php else: ?>
        <div class="preview-section">
            <h2>CSV Import Preview</h2>
            
            <div class="preview-summary">
                <div class="summary-card card-add">
                    <h3>New Stores</h3>
                    <div class="count"><?php echo count($preview['to_add']); ?></div>
                </div>
                <div class="summary-card card-update">
                    <h3>Updated Stores</h3>
                    <div class="count"><?php echo count($preview['to_update']); ?></div>
                </div>
                <div class="summary-card card-close">
                    <h3>Closed Stores</h3>
                    <div class="count"><?php echo count($preview['to_close']); ?></div>
                </div>
                <div class="summary-card card-error">
                    <h3>Errors</h3>
                    <div class="count"><?php echo count($preview['geocode_errors']); ?></div>
                </div>
            </div>
            
            <?php if (!empty($preview['to_add'])): ?>
                <h3>New Stores to Add (<?php echo count($preview['to_add']); ?>)</h3>
                <table>
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Address</th>
                            <th>Latitude</th>
                            <th>Longitude</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($preview['to_add'] as $store): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($store['name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($store['address'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo number_format($store['lat'], 6); ?></td>
                                <td><?php echo number_format($store['lng'], 6); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
            
            <?php if (!empty($preview['to_update'])): ?>
                <h3>Stores to Update (<?php echo count($preview['to_update']); ?>)</h3>
                <p style="color: #004085; background-color: #cce5ff; padding: 10px; border-radius: 4px;">
                    These stores will be updated because their addresses have changed. New coordinates will be calculated.
                </p>
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Name</th>
                            <th>Old Address</th>
                            <th>New Address</th>
                            <th>New Latitude</th>
                            <th>New Longitude</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($preview['to_update'] as $store): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($store['store_id'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($store['name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($store['old_address'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($store['new_address'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo number_format($store['lat'], 6); ?></td>
                                <td><?php echo number_format($store['lng'], 6); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
            
            <?php if (!empty($preview['to_close'])): ?>
                <h3>Stores to Close (<?php echo count($preview['to_close']); ?>)</h3>
                <p style="color: #856404; background-color: #fff3cd; padding: 10px; border-radius: 4px;">
                    These stores are in the database but no longer appear in the CSV file. They will be marked as closed.
                </p>
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Name</th>
                            <th>Address</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($preview['to_close'] as $store): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($store['id'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($store['name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($store['address'], ENT_QUOTES, 'UTF-8'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
            
            <?php if (!empty($preview['geocode_errors'])): ?>
                <h3>Geocoding Errors (<?php echo count($preview['geocode_errors']); ?>)</h3>
                <table style="border: 2px solid #dc3545;">
                    <thead>
                        <tr style="background-color: #f8d7da;">
                            <th>ID</th>
                            <th>Name</th>
                            <th>Address</th>
                            <th>Error</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($preview['geocode_errors'] as $error): ?>
                            <tr>
                                <td><?php echo $error['store_id'] ? htmlspecialchars($error['store_id'], ENT_QUOTES, 'UTF-8') : 'N/A'; ?></td>
                                <td><?php echo htmlspecialchars($error['name'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($error['address'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($error['error'], ENT_QUOTES, 'UTF-8'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
            
            <form action="upload_csv.php" method="POST" style="margin-top: 20px;">
                <div class="action-buttons">
                    <button type="submit" name="action" value="confirm" class="btn-confirm">✓ Confirm Import</button>
                    <button type="submit" name="action" value="reject" class="btn-reject">✗ Reject & Upload Different File</button>
                </div>
            </form>
        </div>
    <?php endif; ?>
</body>
</html>
