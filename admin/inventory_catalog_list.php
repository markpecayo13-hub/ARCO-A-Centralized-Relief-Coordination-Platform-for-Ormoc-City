<?php
require_once __DIR__.'/session.php';
admin_require_login();
require_once __DIR__.'/../dbconnect.php';
require_once __DIR__.'/includes/inventory.php';
header('Content-Type: application/json');
ensure_inventory_items_schema($conn);
$items=[];
if ($res=$conn->query("SELECT id,item_name,brand,variant,sku,goods_type,category,subcategory,unit,unit_size,price_per_unit FROM inventory_items WHERE active=1 ORDER BY item_name")){
  while($r=$res->fetch_assoc()) $items[]=$r;
}
// Recently used: last 10 distinct inventory_item_id from relief_goods
$recent=[];
if (column_exists($conn,'relief_goods','inventory_item_id')) {
  if ($r2=$conn->query("SELECT DISTINCT inventory_item_id FROM relief_goods WHERE inventory_item_id IS NOT NULL ORDER BY id DESC LIMIT 30")){
    $ids=[]; while($rw=$r2->fetch_assoc()) $ids[]=(int)$rw['inventory_item_id'];
    if ($ids){
      $idList=implode(',',array_map('intval',$ids));
      if ($r3=$conn->query("SELECT id,item_name,brand,variant,sku,goods_type,category,subcategory,unit,unit_size,price_per_unit FROM inventory_items WHERE id IN ($idList) ORDER BY FIELD(id,$idList)")){
        while($rr=$r3->fetch_assoc()) $recent[]=$rr;
      }
    }
  }
}
echo json_encode(['ok'=>true,'items'=>$items,'recent'=>$recent]);
