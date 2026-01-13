<?php
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/../../dbconnect.php';

function ensure_purok_schema(mysqli $conn): void {
    $conn->query("CREATE TABLE IF NOT EXISTS barangay_puroks (\n        id INT AUTO_INCREMENT PRIMARY KEY,\n        barangay_name VARCHAR(150) NOT NULL,\n        purok_name VARCHAR(150) NOT NULL,\n        households_count INT NOT NULL DEFAULT 0,\n        color_hex VARCHAR(10) NULL,\n        geojson MEDIUMTEXT NULL,\n        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,\n        UNIQUE KEY uq_barangay_purok (barangay_name, purok_name),\n        INDEX idx_barangay (barangay_name)\n    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
}

function get_liga_barangay_name(): string {
    // Attempt session source; fallback to brgyliga table via username if needed
    $barangay = $_SESSION['brgyliga_barangay_name'] ?? '';
    if ($barangay !== '') return $barangay;
    $username = $_SESSION['brgyliga_username'] ?? '';
    global $conn; if (!$conn) return '';
    if ($username !== '' && $conn->query("SHOW TABLES LIKE 'brgyliga'")) {
        if ($st = $conn->prepare("SELECT barangay_name FROM brgyliga WHERE username=? LIMIT 1")) {
            $st->bind_param('s',$username); if ($st->execute()) { $res=$st->get_result(); if ($r=$res->fetch_assoc()) { $barangay = (string)($r['barangay_name'] ?? ''); } }
            $st->close();
        }
    }
    return $barangay;
}

function list_puroks(mysqli $conn, string $barangay): array {
    ensure_purok_schema($conn);
    $rows = [];
    if ($barangay === '') return $rows;
    if ($st = $conn->prepare("SELECT id, purok_name, households_count, color_hex, geojson FROM barangay_puroks WHERE barangay_name=? ORDER BY purok_name")) {
        $st->bind_param('s',$barangay); $st->execute(); $res=$st->get_result();
        while($r=$res->fetch_assoc()) { $rows[] = $r; }
        $st->close();
    }
    return $rows;
}

function save_purok(mysqli $conn, string $barangay, string $purok, int $households, ?string $color, ?string $geojson): array {
    ensure_purok_schema($conn);
    if ($barangay === '' || $purok === '') return ['ok'=>false,'error'=>'Missing barangay or purok'];
    if ($households < 0) $households = 0;
    $color = $color ? substr(preg_replace('/[^A-Fa-f0-9#]/','',$color),0,7) : null;
    $geojson = $geojson ? $geojson : null;
    // Upsert logic
    if ($st = $conn->prepare("SELECT id FROM barangay_puroks WHERE barangay_name=? AND purok_name=? LIMIT 1")) {
        $st->bind_param('ss',$barangay,$purok); $st->execute(); $res=$st->get_result(); $existing = $res->fetch_assoc(); $st->close();
        if ($existing) {
            if ($up = $conn->prepare("UPDATE barangay_puroks SET households_count=?, color_hex=?, geojson=? WHERE id=?")) {
                $id = (int)$existing['id']; $up->bind_param('issi',$households,$color,$geojson,$id); if(!$up->execute()) { $err=$conn->error; $up->close(); return ['ok'=>false,'error'=>$err]; } $up->close();
                return ['ok'=>true,'id'=>$id,'mode'=>'updated'];
            }
            return ['ok'=>false,'error'=>'Update prepare failed'];
        } else {
            if ($ins = $conn->prepare("INSERT INTO barangay_puroks (barangay_name,purok_name,households_count,color_hex,geojson) VALUES (?,?,?,?,?)")) {
                $ins->bind_param('ssiss',$barangay,$purok,$households,$color,$geojson); if(!$ins->execute()){ $err=$conn->error; $ins->close(); return ['ok'=>false,'error'=>$err]; } $id=(int)$ins->insert_id; $ins->close();
                return ['ok'=>true,'id'=>$id,'mode'=>'created'];
            }
            return ['ok'=>false,'error'=>'Insert prepare failed'];
        }
    }
    return ['ok'=>false,'error'=>'Select prepare failed'];
}

function delete_purok(mysqli $conn, string $barangay, int $id): array {
    ensure_purok_schema($conn);
    if ($id <= 0) return ['ok'=>false,'error'=>'Invalid id'];
    if ($barangay === '') return ['ok'=>false,'error'=>'Missing barangay'];
    if ($st = $conn->prepare("DELETE FROM barangay_puroks WHERE id=? AND barangay_name=?")) {
        $st->bind_param('is',$id,$barangay); if(!$st->execute()){ $err=$conn->error; $st->close(); return ['ok'=>false,'error'=>$err]; } $affected = $st->affected_rows; $st->close();
        return ['ok'=>true,'deleted'=>$affected>0];
    }
    return ['ok'=>false,'error'=>'Delete prepare failed'];
}

?>