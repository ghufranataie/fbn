<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once "../db.php";
require_once "../functions.php";

$db = new Database();
$conn = $db->getConnection();
$value = new DataValues($conn);

$request_method = $_SERVER["REQUEST_METHOD"];

switch ($request_method) {
    case 'GET':    getItem();    break;
    case 'POST':   addItem();    break;
    case 'PUT':    updateItem(); break;
    case 'DELETE': deleteItem(); break;
    default:
        http_response_code(405);
        header('Allow: GET, POST, PUT, DELETE, OPTIONS');
        echo json_encode(["message" => "Method Not Allowed"]);
        break;
}


function getItem(){
    global $conn, $value;
    try {
        $stmtGetItems = $conn->prepare("SELECT itemID, itemName, itemDescription, itemUnit, itemLength, itemHeight, itemWidth, itemWeight, itemCategory, itemQty, itemQtyPerPeice, 
            round(((i.itemLength*i.itemHeight*i.itemWidth)/1000000),4) as CBM,
            round(((i.itemLength*i.itemHeight*i.itemWidth)/1000000) * i.itemQty,4) as 'totalCBM',
            case when shiID is null then 'Godown' else s.shpContainerNo end as Status
            from items i
        left join shippingItems si on si.shiItem = i.itemID
        left join shippings s on s.shpID = si.shiShippingID where itemHeader = ?");

        if(isset($_GET['id'])){
            $stmtGetReceivings = $conn->prepare("SELECT itrID as receivingNo, perID, concat(p.perName, ' ', p.perLastName) as fullName,  case when itrReferalCode is null or itrReferalCode ='' then p.perCode else itrReferalCode end as customerCode, s.stgName
                from itemReceiving r
                join personal p on p.perID = r.itrCustomer
                join storages s on s.stgID = r.itrStorage where itrID = ?");
            $stmtGetReceivings->execute([$_GET['id']]);
            $receivings = $stmtGetReceivings->fetch(PDO::FETCH_ASSOC);

            $stmtGetItems->execute([$_GET['id']]);
            $receivings['items'] = $stmtGetItems->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode($receivings);
        
        }else{
            $stmtGetReceivings = $conn->prepare("SELECT itrID as receivingNo, perID, concat(p.perName, ' ', p.perLastName) as fullName,  case when itrReferalCode is null or itrReferalCode ='' then p.perCode else itrReferalCode end as customerCode, s.stgName
                from itemReceiving r
                join personal p on p.perID = r.itrCustomer
                join storages s on s.stgID = r.itrStorage order by itrID DESC");
            $stmtGetReceivings->execute();
            $receivings = $stmtGetReceivings->fetchALL(PDO::FETCH_ASSOC);

            foreach($receivings as &$receiving){
                $stmtGetItems->execute([$receiving['receivingNo']]);
                $receiving['items'] = $stmtGetItems->fetchAll(PDO::FETCH_ASSOC);
            }
            unset($receiving);
            echo json_encode($receivings);
        }
    } catch (\Throwable $th) {
        //throw $th;
        echo json_encode([
            'msg'   => 'failed',
            'error' => $th->getMessage(),
            'line'  => $th->getLine(),
            'file'  => $th->getFile(),
        ], JSON_PRETTY_PRINT);
    }

}

function addItem(){
    global $conn, $value;
    
    $data = json_decode(file_get_contents("php://input"), true);
    
    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(["msg" => "failed", "error" => "Invalid or missing JSON body"]);
        return;
    }

    $user = $data['user'];
    $personal = $data['itrCustomer'];
    $referalCode = $data['itrReferalCode'];
    $storage = $data['itrStorage'];
    $remarks = $data['irtRemarks'];
    $entryDate = $data['itrEntryDate'];
    $items = $data['items'];

    try {
        $conn->beginTransaction();
        $stmtAddReceiving = $conn->prepare("INSERT INTO itemReceiving (itrCustomer, itrReferalCode, itrStorage, itrRemarks, itrEntryDate) VALUES (?,?,?,?,?)");
        $stmtAddReceiving->execute([$personal, $referalCode, $storage, $remarks, $entryDate]);
        $receivingNo = $conn->lastInsertId();

        foreach ($items as $item){
            $Name = $item['itemName'];
            $description = $item['itemDescription'];
            $unit = $item['itemUnit'];
            $lenght = $item['itemLength'];
            $height = $item['itemHeight'];
            $width = $item['itemWidth'];
            $weight = $item['itemWeight'];
            $category = $item['itemCategory'];
            $qty = $item['itemQty'];
            $qtyPerPeice = $item['itemQtyPerPeice'];

            $stmtAddItem = $conn->prepare("INSERT INTO items (itemHeader, itemName, itemDescription, itemUnit, itemLength, itemHeight, itemWidth, itemWeight, 
            itemCategory, itemQty, itemQtyPerPeice, itemEntryDate, itemUpdatedAt) VALUES (?,?,?,?,?,?,?,?,?,?,?,now(),now())");
            $stmtAddItem->execute([$receivingNo, $Name, $description, $unit, $lenght, $height, $width, $weight, $category, $qty, $qtyPerPeice]);

        }
        if ($conn->inTransaction()) {
            $conn->commit();
            $value->generateUserActivityLog(
                $user,
                "Items Add",
                "Receiving ID: $receivingNo, From Customer ID: $personal, By Referal Code: $referalCode"
            );
        }

        echo json_encode([
            "msg" => "success",
            "data" => $data
        ]);

    } catch (\Throwable $th) {
        // Rollback if transaction is still active
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        echo json_encode([
            'msg'   => 'failed',
            'error' => $th->getMessage(),
            'line'  => $th->getLine(),
            'file'  => $th->getFile(),
        ], JSON_PRETTY_PRINT);
    }
}

function updateItem(){
    global $conn, $value;

    $data = json_decode(file_get_contents("php://input"), true);

    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Invalid or missing JSON body"]);
        return;
    }

    $id          = (int)($data['itrID'] ?? 0);
    $user        = $data['user'] ?? '';
    $personal    = $data['itrCustomer'];
    $referalCode = $data['itrReferalCode'];
    $storage     = $data['itrStorage'];
    $remarks     = $data['irtRemarks'];
    $entryDate   = $data['itrEntryDate'];
    $items       = $data['items'];

    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Missing itrID"]);
        return;
    }

    try {
        $conn->beginTransaction();

        // 1) Update header
        $stmtHeader = $conn->prepare(
            "UPDATE itemReceiving
                SET itrCustomer=?, itrReferalCode=?, itrStorage=?, itrRemarks=?, itrEntryDate=?
              WHERE itrID=?"
        );
        $stmtHeader->execute([$personal, $referalCode, $storage, $remarks, $entryDate, $id]);

        // 2) Upsert items — existing IDs update, new rows insert
        foreach ($items as $item) {
            $itemID       = isset($item['itemID']) ? (int)$item['itemID'] : 0;
            $Name         = $item['itemName'];
            $description  = $item['itemDescription'];
            $unit         = $item['itemUnit'];
            $lenght       = $item['itemLength'];
            $height       = $item['itemHeight'];
            $width        = $item['itemWidth'];
            $weight       = $item['itemWeight'];
            $category     = $item['itemCategory'];
            $qty          = $item['itemQty'];
            $qtyPerPeice  = $item['itemQtyPerPeice'];

            if ($itemID > 0) {
                $stmtItem = $conn->prepare(
                    "UPDATE items SET
                        itemHeader=?, itemName=?, itemDescription=?, itemUnit=?,
                        itemLength=?, itemHeight=?, itemWidth=?, itemWeight=?,
                        itemCategory=?, itemQty=?, itemQtyPerPeice=?,
                        itemUpdatedAt=NOW()
                     WHERE itemID=? AND itemHeader=?"
                );
                $stmtItem->execute([
                    $id,                          // ← was $receivingNo (undefined)
                    $Name, $description, $unit, $lenght, $height, $width, $weight,
                    $category, $qty, $qtyPerPeice,
                    $itemID, $id,
                ]);
            } else {
                $stmtItem = $conn->prepare(
                    "INSERT INTO items
                        (itemHeader, itemName, itemDescription, itemUnit, itemLength, itemHeight,
                         itemWidth, itemWeight, itemCategory, itemQty, itemQtyPerPeice,
                         itemEntryDate, itemUpdatedAt)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())"
                );
                $stmtItem->execute([
                    $id,
                    $Name, $description, $unit, $lenght, $height, $width, $weight,
                    $category, $qty, $qtyPerPeice,
                ]);
            }
        }

        // 3) Delete items removed in the UI
        $keep = [];
        foreach ($items as $item) {
            if (!empty($item['itemID'])) $keep[] = (int)$item['itemID'];
        }
        if (!empty($keep)) {
            $ph  = implode(',', array_fill(0, count($keep), '?'));
            $del = $conn->prepare("DELETE FROM items WHERE itemHeader=? AND itemID NOT IN ($ph)");
            $del->execute(array_merge([$id], $keep));
        }

        $conn->commit();

        $value->generateUserActivityLog(
            $user,
            "Items Updated",
            "Receiving ID: $id, From Customer ID: $personal, By Referal Code: $referalCode"
        );

        echo json_encode([
            "success" => true,
            "status"  => "success",
            "msg"     => "success",
            "message" => "Goods updated successfully.",
            "data"    => ["receivingNo" => $id],
        ]);
    } catch (\Throwable $th) {
        if ($conn->inTransaction()) $conn->rollBack();
        if (!headers_sent()) http_response_code(500);
        echo json_encode([
            "success" => false,
            "status"  => "error",
            "msg"     => "failed",
            "message" => $th->getMessage(),
            "line"    => $th->getLine(),
        ]);
    }
}



?>