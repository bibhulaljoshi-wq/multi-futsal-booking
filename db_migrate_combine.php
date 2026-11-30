<?php
require 'db.php';
try {
    $pdo->exec("ALTER TABLE courts ADD COLUMN images TEXT DEFAULT NULL");
    
    // Attempt to migrate existing images
    $courts = $pdo->query("SELECT id FROM courts")->fetchAll(PDO::FETCH_ASSOC);
    foreach($courts as $c) {
        $imgs = $pdo->prepare("SELECT image_path FROM court_images WHERE court_id = ?");
        $imgs->execute([$c['id']]);
        $paths = $imgs->fetchAll(PDO::FETCH_COLUMN);
        if(count($paths) > 0) {
            $json = json_encode($paths);
            $pdo->prepare("UPDATE courts SET images = ? WHERE id = ?")->execute([$json, $c['id']]);
        }
    }
    
    $pdo->exec("DROP TABLE IF EXISTS court_images");
    echo "Migration successful: courts table updated with JSON images column and court_images table dropped.";
} catch(Exception $e) {
    echo "Error: " . $e->getMessage();
}
?>
