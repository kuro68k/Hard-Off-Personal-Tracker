<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Ensure PHP handles everything in UTF-8 encoding
//mb_internal_encoding("UTF-8");
//mb_http_input("UTF-8");
//mb_http_output("UTF-8");

require_once 'includes/db.php';  // Ensure database connection is included
require_once 'includes/reverse_geocode_api_key.php';

// Extract postal code from address (format: 〒123-4567 ...)
function extract_postal_code($address) {
    // Look for postal code pattern: 〒 followed by digits and hyphen
    if (preg_match('/〒(\d+-\d+)/', $address, $matches)) {
        return $matches[1];  // Returns "123-4567"
    }
    return null;
}

function normalize_store_type($value) {
    $value = trim((string)$value);
    if ($value === '') {
        return 'hard off';
    }

    $normalized = strtolower($value);
    $normalized = str_replace(['-', '_'], ' ', $normalized);
    $normalized = preg_replace('/\s+/', ' ', $normalized);
    $normalized = trim($normalized);

    $aliases = [
        'hard off' => 'hard off',
        'hardoff' => 'hard off',
        'hard off store' => 'hard off',
        'hard off shop' => 'hard off',
        'hard gakki' => 'hard_gakki',
        'hardgakki' => 'hard_gakki',
        'hard pc' => 'hard_pc',
        'hardpc' => 'hard_pc',
        'kamerakan' => 'kamerakan',
        'camera kan' => 'kamerakan',
        'kougukan' => 'kougukan',
        'kou gu kan' => 'kougukan',
        'toolkan' => 'kougukan',
    ];

    if (array_key_exists($normalized, $aliases)) {
        return $aliases[$normalized];
    }

    if (strpos($normalized, 'hard off') !== false || strpos($normalized, 'hardoff') !== false) {
        return 'hard off';
    }
    if (strpos($normalized, 'hard gakki') !== false || strpos($normalized, 'hardgakki') !== false) {
        return 'hard_gakki';
    }
    if (strpos($normalized, 'hard pc') !== false || strpos($normalized, 'hardpc') !== false) {
        return 'hard_pc';
    }
    if (strpos($normalized, 'kamerakan') !== false || strpos($normalized, 'camera') !== false) {
        return 'kamerakan';
    }
    if (strpos($normalized, 'kougukan') !== false || strpos($normalized, 'kou gu kan') !== false || strpos($normalized, 'tool') !== false) {
        return 'kougukan';
    }

    return 'hard off';
}

function extract_store_type($row, $header = []) {
    $header_names = array_map(function($value) {
        return strtolower(trim((string)$value));
    }, $header);

    foreach ($header_names as $idx => $column_name) {
        if (in_array($column_name, ['data5', 'store_type', 'store type', 'type', 'shop_type'], true)) {
            $value = $row[$idx] ?? '';
            return normalize_store_type($value);
        }
    }

    foreach ($row as $value) {
        $normalized = normalize_store_type($value);
        if ($normalized !== 'hard off') {
            return $normalized;
        }
    }

    return 'hard off';
}

// Geocoding function to get lat, lng from address
function geocode_address($address) {
    global $GOOGLE_MAPS_API_KEY;  // Declare as global to access the variable
    
    $address = urlencode($address);  // Ensure the address is URL encoded

    // Check if address was properly encoded and is not empty
    if (empty($address)) {
        return [null, null]; // Return null coordinates if the address is empty
    }

    $url = "https://maps.googleapis.com/maps/api/geocode/json?address=" . $address . "&key=" . $GOOGLE_MAPS_API_KEY;
    
    $response = file_get_contents($url);
    $data = json_decode($response, true);
    
    if ($data['status'] == 'OK') {
        $lat = $data['results'][0]['geometry']['location']['lat'];
        $lng = $data['results'][0]['geometry']['location']['lng'];
        return [$lat, $lng];
    } else {
        return [null, null];  // Return null if geocoding fails
    }
}

// Function to check if a store already exists in the database by name and postal code
function store_exists($name, $address) {
    global $pdo;
    $postal_code = extract_postal_code($address);
    
    // Try to match by postal code first (more reliable)
    if ($postal_code) {
        $stmt = $pdo->prepare("SELECT id, address, store_type FROM stores WHERE name = ? AND address LIKE ?");
        $stmt->execute([$name, "%{$postal_code}%"]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($result) {
            return [
                'id' => (int)$result['id'],
                'old_address' => $result['address'],
                'old_store_type' => $result['store_type'] ?? 'hard off',
            ];
        }
    }
    
    // Fallback: match by name + exact address
    $stmt = $pdo->prepare("SELECT id, address, store_type FROM stores WHERE name = ? AND address = ?");
    $stmt->execute([$name, $address]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($result) {
        return [
            'id' => (int)$result['id'],
            'old_address' => $result['address'],
            'old_store_type' => $result['store_type'] ?? 'hard off',
        ];
    }
    
    return false;  // return false if no match
}

// Generate a preview of what the CSV import will do without actually modifying the database
function preview_csv($csv) {
    global $pdo;
    
    $preview = [
        'to_add' => [],
        'to_update' => [],
        'to_close' => [],
        'geocode_errors' => [],
    ];
    
    $first = true;
    $csv_postal_codes = [];  // Track postal codes from CSV
    
    $header = $csv[0] ?? [];

    foreach ($csv as $row) {
        if ($first) {
            $first = false;
            continue;
        }
        
        if (count($row) < 5)
            continue;
        
        $name = $row[3];
        $address = $row[4];
        $store_type = extract_store_type($row, $header);
        $postal_code = extract_postal_code($address);
        
        // Track this postal code as being in the CSV
        if ($postal_code) {
            $csv_postal_codes[] = $postal_code;
        }
        
        $existing = store_exists($name, $address);
        
        if ($existing) {
            $needs_type_update = ($existing['old_store_type'] ?? 'hard off') !== $store_type;
            $needs_address_update = $existing['old_address'] !== $address;

            if ($needs_address_update || $needs_type_update) {
                $lat = null;
                $lng = null;

                if ($needs_address_update) {
                    list($lat, $lng) = geocode_address($address);
                    if ($lat === null) {
                        $preview['geocode_errors'][] = [
                            'store_id' => $existing['id'],
                            'name' => $name,
                            'address' => $address,
                            'error' => 'Unable to geocode address',
                        ];
                        continue;
                    }
                } else {
                    $stmt = $pdo->prepare("SELECT lat, lng FROM stores WHERE id = ?");
                    $stmt->execute([$existing['id']]);
                    $coords = $stmt->fetch(PDO::FETCH_ASSOC);
                    if ($coords) {
                        $lat = $coords['lat'];
                        $lng = $coords['lng'];
                    }
                }

                $preview['to_update'][] = [
                    'store_id' => $existing['id'],
                    'name' => $name,
                    'old_address' => $existing['old_address'],
                    'new_address' => $address,
                    'old_store_type' => $existing['old_store_type'] ?? 'hard off',
                    'new_store_type' => $store_type,
                    'lat' => $lat,
                    'lng' => $lng,
                ];
            }
        } else {
            // Would add new store
            list($lat, $lng) = geocode_address($address);
            if ($lat === null) {
                $preview['geocode_errors'][] = [
                    'store_id' => null,
                    'name' => $name,
                    'address' => $address,
                    'error' => 'Unable to geocode address',
                ];
            } else {
                $preview['to_add'][] = [
                    'name' => $name,
                    'address' => $address,
                    'store_type' => $store_type,
                    'lat' => $lat,
                    'lng' => $lng,
                ];
            }
        }
    }
    
    // Find stores in DB that are no longer in the CSV (by postal code)
    if (!empty($csv_postal_codes)) {
        // Get unique postal codes
        $unique_postal_codes = array_unique($csv_postal_codes);
        
        // Get all open stores and check each one
        $stmt = $pdo->prepare("SELECT id, name, address FROM stores WHERE is_closed = 0");
        $stmt->execute();
        $all_stores = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        foreach ($all_stores as $store) {
            $store_postal = extract_postal_code($store['address']);
            
            // If store has a postal code and it's not in the CSV, mark for closing
            if ($store_postal && !in_array($store_postal, $csv_postal_codes)) {
                $preview['to_close'][] = [
                    'id' => $store['id'],
                    'name' => $store['name'],
                    'address' => $store['address'],
                ];
            }
        }
    }
    
    return $preview;
}

// Process the CSV file and insert data into the database
function process_csv($csv, $confirmed = false) {
    global $pdo;

	if (!$confirmed) {
		return preview_csv($csv);  // Return preview if not confirmed
	}

	$first = true;
    $added_count = 0;
    $updated_count = 0;
    $unchanged_count = 0;
    $closed_count = 0;
    
    $csv_postal_codes = [];  // Track postal codes from CSV

    $header = $csv[0] ?? [];

    foreach ($csv as $row) {
		if ($first) {
			$first = false;
			continue;
		}
		
		if (count($row) < 5)
			continue;
            
        $name = $row[3];  // Store name
        $address = $row[4];  // Store address
        $store_type = extract_store_type($row, $header);
        $postal_code = extract_postal_code($address);
        
        // Track this postal code as being in the CSV
        if ($postal_code) {
            $csv_postal_codes[] = $postal_code;
        }

        $existing = store_exists($name, $address);

		if ($existing) {
			$needs_type_update = ($existing['old_store_type'] ?? 'hard off') !== $store_type;
			$needs_address_update = $existing['old_address'] !== $address;

			if ($needs_address_update || $needs_type_update) {
				$lat = null;
				$lng = null;

				if ($needs_address_update) {
					list($lat, $lng) = geocode_address($address);
					if ($lat === null) {
						echo "Unable to geocode updated address for store id {$existing['id']}<br>\n";
						continue;
					}
				} else {
					$stmt = $pdo->prepare("SELECT lat, lng FROM stores WHERE id = ?");
					$stmt->execute([$existing['id']]);
					$coords = $stmt->fetch(PDO::FETCH_ASSOC);
					if ($coords) {
						$lat = $coords['lat'];
						$lng = $coords['lng'];
					}
				}

				$stmt = $pdo->prepare("
					UPDATE stores 
					SET address = ?, lat = ?, lng = ?, store_type = ?
					WHERE id = ?
				");
				$stmt->execute([$address, $lat, $lng, $store_type, $existing['id']]);

				$reason = $needs_address_update ? 'address or type updated' : 'store type updated';
				echo "Updated store {$existing['id']}: {$name} ({$reason})<br>\n";
                $updated_count++;
			} else {
				$unchanged_count++;
			}
			continue;
		}

        // Geocode the address to get latitude and longitude
        list($lat, $lng) = geocode_address($address);
		if ($lat == null) {
            echo "Unable to get latitude and longitude: $name at $address <br>\n";
            continue;
		}

        // Insert store into the 'stores' table
        $stmt = $pdo->prepare("INSERT INTO stores (name, address, lat, lng, store_type) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$name, $address, $lat, $lng, $store_type]);
    
        echo "Added: $name at $address <br>\n";
        $added_count++;
	}
    
    // Mark stores as closed if their postal codes are no longer in the CSV
    if (!empty($csv_postal_codes)) {
        $unique_postal_codes = array_unique($csv_postal_codes);
        
        // Get all open stores and check if they should be closed
        $stmt = $pdo->prepare("SELECT id, name, address FROM stores WHERE is_closed = 0");
        $stmt->execute();
        $all_stores = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        foreach ($all_stores as $store) {
            $store_postal = extract_postal_code($store['address']);
            
            // If store has a postal code and it's not in the CSV, mark as closed
            if ($store_postal && !in_array($store_postal, $unique_postal_codes)) {
                $update_stmt = $pdo->prepare("UPDATE stores SET is_closed = 1 WHERE id = ?");
                $update_stmt->execute([$store['id']]);
                echo "Closed: {$store['id']} | {$store['name']}<br>\n";
                $closed_count++;
            }
        }
    }

    echo "<br><strong>Summary: Added $added_count new stores, Updated $updated_count existing stores, Left $unchanged_count stores unchanged, Closed $closed_count stores</strong><br>";
}
?>