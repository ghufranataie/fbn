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

function getReceivingWithItems($id){
    global $conn;
    try {
        $stmtGetItems = $conn->prepare("SELECT itemID, itemName, itemDescription, itemUnit, itemLength, itemHeight, itemWidth, itemWeight, itemCategory, itemQty, itemQtyPerPeice, 
            round(((i.itemLength*i.itemHeight*i.itemWidth)/1000000),4) as CBM,
            round(((i.itemLength*i.itemHeight*i.itemWidth)/1000000) * i.itemQty,4) as 'totalCBM',
            i.itemStatus
            from items i
        left join shippingItems si on si.shiItem = i.itemID
        left join shippings s on s.shpID = si.shiShippingID where i.itemHeader = ?");

        $stmtGetReceivings = $conn->prepare("SELECT r.itrID as receivingNo, p.perID, concat(p.perName, ' ', p.perLastName) as fullName, 
            case when r.itrReferalCode is null or r.itrReferalCode ='' then p.perCode else r.itrReferalCode end as customerCode, r.itrRemarks, r.itrEntryDate
            from itemReceiving r
            join personal p on p.perID = r.itrCustomer
            where r.itrID = ?");
        $stmtGetReceivings->execute([$id]);
        $receivings = $stmtGetReceivings->fetch(PDO::FETCH_ASSOC);

        $stmtGetItems->execute([$id]);
        $receivings['items'] = $stmtGetItems->fetchAll(PDO::FETCH_ASSOC);
        return $receivings;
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

function getItem(){
    global $conn, $value;
    try {
        $sqlHeader = "SELECT r.itrID AS receivingNo,  p.perID,   CONCAT(p.perName, ' ', p.perLastName) AS fullName,  
                min(s.stgID) AS stgID,  GROUP_CONCAT(DISTINCT s.stgName) AS stgName,
                CASE
                    WHEN r.itrReferalCode IS NULL OR r.itrReferalCode = ''
                    THEN p.perCode
                    ELSE r.itrReferalCode
                END AS customerCode,
                r.itrRemarks,
                r.itrEntryDate
            FROM itemReceiving r
            JOIN items i ON i.itemHeader = r.itrID
            JOIN storages s ON s.stgID = i.itemStorage
            JOIN personal p ON p.perID = r.itrCustomer";
        $stmtGetItems = $conn->prepare("SELECT itemID, itemName, itemDescription, itemUnit, itemLength, itemHeight, itemWidth, itemWeight, itemCategory, itemQty, itemQtyPerPeice, 
            round(((i.itemLength*i.itemHeight*i.itemWidth)/1000000),4) as CBM,
            round(((i.itemLength*i.itemHeight*i.itemWidth)/1000000) * i.itemQty,4) as 'totalCBM',
            case when si.shiShippingID is null then i.itemStatus else s.shpContainerNo end as Status,
            i.itemShpPriority,
            case when si.shiWeightPrice > 0 then si.shiWeightPrice when si.shiCBMPrice > 0 then si.shiCBMPrice else 0 end as price,
            case when si.shiWeightPrice > 0 then 'Weight' when si.shiCBMPrice > 0 then 'CBM' else '' end as weightCBM
            from items i
            left join shippingItems si on si.shiItem = i.itemID
            left join shippings s on s.shpID = si.shiShippingID where i.itemHeader = ?");

        if(isset($_GET['id'])){
            $stmtGetReceivings = $conn->prepare($sqlHeader . " where r.itrID = ? GROUP BY r.itrID");
            $stmtGetReceivings->execute([$_GET['id']]);
            $receivings = $stmtGetReceivings->fetch(PDO::FETCH_ASSOC);

            $stmtGetItems->execute([$_GET['id']]);
            $receivings['items'] = $stmtGetItems->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode($receivings, JSON_PRETTY_PRINT);
        
        }else{
            $stmtGetReceivings = $conn->prepare($sqlHeader . " GROUP BY r.itrID order by r.itrID DESC");
            $stmtGetReceivings->execute();
            $receivings = $stmtGetReceivings->fetchALL(PDO::FETCH_ASSOC);

            foreach($receivings as &$receiving){
                $stmtGetItems->execute([$receiving['receivingNo']]);
                $receiving['items'] = $stmtGetItems->fetchAll(PDO::FETCH_ASSOC);
            }
            unset($receiving);
            echo json_encode($receivings, JSON_PRETTY_PRINT);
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
        $stmtAddReceiving = $conn->prepare("INSERT INTO itemReceiving (itrCustomer, itrReferalCode, itrRemarks, itrEntryDate) VALUES (?,?,?,?)");
        $stmtAddReceiving->execute([$personal, $referalCode, $remarks, $entryDate]);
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
            $price = $item['price'];
            $priceMasure = $item['weightCBM'];
            $priority = $item['itemShpPriority'] ?? null;

            $stmtAddItem = $conn->prepare("INSERT INTO items (itemHeader, itemName, itemDescription, itemUnit, itemLength, itemHeight, itemWidth, itemWeight, 
            itemCategory, itemQty, itemQtyPerPeice, itemStorage, itemShpPriority, itemEntryDate, itemUpdatedAt) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,now(),now())");
            $stmtAddItem->execute([$receivingNo, $Name, $description, $unit, $lenght, $height, $width, $weight, $category, $qty, $qtyPerPeice, $storage, $priority]);
            $itemID = $conn->lastInsertId();
            $stmtAddItemToShipping = $conn->prepare("INSERT INTO shippingItems (shiItem, shiWeightPrice, shiCBMPrice, shiEntryDate) VALUES (?, ?, ?, ?)");
            $stmtAddItemToShipping->execute([$itemID, $priceMasure === 'weight' ? $price : 0, $priceMasure === 'cbm' ? $price : 0, date('Y-m-d H:i:s')]);
        }
        if ($conn->inTransaction()) {
            $conn->commit();
            $value->generateUserActivityLog(
                $user,
                "Receiving Items Add",
                "Receiving ID: $receivingNo, From Customer ID: $personal, By Referal Code: $referalCode"
            );
        }
        $addResult = getReceivingWithItems($receivingNo);

        echo json_encode([
            "msg" => "success",
            "data" => $addResult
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
        echo json_encode(["msg" => "failed", "error" => "Invalid or missing JSON body"]);
        return;
    }

    $user         = $data['user']            ?? null;
    $id           = $data['itrID']           ?? null;
    $personal     = $data['itrCustomer']     ?? null;
    $referalCode  = $data['itrReferalCode']  ?? null;
    $storage      = $data['itrStorage']      ?? null;
    $remarks      = $data['irtRemarks']      ?? null;
    $entryDate    = $data['itrEntryDate']    ?? null;
    $items        = $data['items']           ?? [];

    if (!$id) {
        http_response_code(400);
        echo json_encode(["msg" => "failed", "error" => "itrID is required"]);
        return;
    }

    try {
        $conn->beginTransaction();

        // 1) Update receiving header
        $stmtUpdateReceiving = $conn->prepare("UPDATE itemReceiving SET itrCustomer=?, itrReferalCode=?, itrRemarks=?, itrEntryDate=? WHERE itrID=?");
        $stmtUpdateReceiving->execute([$personal, $referalCode, $remarks, $entryDate, $id]);

        // 2) Fetch existing item IDs for the given receiving ID
        $stmtExisting = $conn->prepare("SELECT itemID FROM items WHERE itemHeader = ?");
        $stmtExisting->execute([$id]);
        $existingIDs = $stmtExisting->fetchAll(PDO::FETCH_COLUMN);
        
        // 3. Collect item IDs received from JSON
        $receivedIDs = [];
        foreach ($items as $item) {
            if (!empty($item['itemID'])) {
                $receivedIDs[] = (int)$item['itemID'];
            }
        }

        // 4. Delete items removed by user
        $deletedIDs = array_diff($existingIDs, $receivedIDs);
        if (!empty($deletedIDs)) {

            $placeholders = implode(',', array_fill(0, count($deletedIDs), '?'));

            // Check if the item is in transportation or shipping container
            $stmtCheckItem = $conn->prepare("SELECT COUNT(*) FROM shippingItems WHERE shiItem IN ($placeholders) and shiShippingID is not NULL");
            $stmtCheckItem->execute(array_values($deletedIDs));
            $itemInShipping = $stmtCheckItem->fetchColumn();

            if ($itemInShipping > 0) {
                throw new Exception(
                    "Item ID $placeholders is in a shipping container and cannot be updated."
                );
            }

            
            $stmtDelete = $conn->prepare("DELETE FROM items WHERE itemHeader = ? AND itemID IN ($placeholders)");
            $stmtDelete->execute(array_merge([$id], array_values($deletedIDs)));

            $stmtDeleteShippingItems = $conn->prepare("DELETE FROM shippingItems WHERE shiItem IN ($placeholders)");
            $stmtDeleteShippingItems->execute(array_values($deletedIDs));
        }

        // 5) Prepare statement for updating existing items
        $stmtUpdateItem = $conn->prepare("UPDATE items  SET itemHeader=?, itemName=?, itemDescription=?, itemUnit=?, itemLength=?, itemHeight=?, itemWidth=?, itemWeight=?, itemQty=?, itemQtyPerPeice=?, itemStorage=?, itemUpdatedAt=NOW(), itemShpPriority=? WHERE itemID=?");
        $stmtUpdateShippingItem = $conn->prepare("UPDATE shippingItems SET shiWeightPrice=?, shiCBMPrice=?, shiEntryDate=? WHERE shiItem=?");

        // 6) Prepare statement for inserting new items
        $stmtInsertItem = $conn->prepare("INSERT INTO items (itemHeader, itemName, itemDescription, itemUnit, itemLength, itemHeight, itemWidth, itemWeight, itemQty, itemQtyPerPeice, itemStorage, itemEntryDate, itemUpdatedAt, itemShpPriority)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW(),?)");
        $stmtAddItemToShipping = $conn->prepare("INSERT INTO shippingItems (shiItem, shiWeightPrice, shiCBMPrice, shiEntryDate) VALUES (?, ?, ?, ?)");

        foreach ($items as $item){
            $Name        = $item['itemName']         ?? null;
            $description = $item['itemDescription']  ?? null;
            $unit        = $item['itemUnit']         ?? null;
            $length      = $item['itemLength']       ?? null;
            $height      = $item['itemHeight']       ?? null;
            $width       = $item['itemWidth']        ?? null;
            $weight      = $item['itemWeight']       ?? null;
            $qty         = $item['itemQty']          ?? null;
            $qtyPerPeice = $item['itemQtyPerPeice']  ?? null;
            $priority    = $item['itemShpPriority']  ?? null;
            $price       = $item['price'];
            $priceMasure = $item['weightCBM'];

            $common = [
                $id,
                $Name, $description, $unit,
                $length, $height, $width, $weight,
                $qty, $qtyPerPeice, $storage, $priority, $price, $priceMasure
            ];

            if (empty($item['itemID'])) {
                // New item added during edit
                $stmtInsertItem->execute($common);
                $stmtAddItemToShipping->execute([$conn->lastInsertId(), $priceMasure === 'weight' ? $price : 0, $priceMasure === 'cbm' ? $price : 0, date('Y-m-d H:i:s')]);
            }
        }

        foreach ($items as $item){
            $Name        = $item['itemName']         ?? null;
            $description = $item['itemDescription']  ?? null;
            $unit        = $item['itemUnit']         ?? null;
            $length      = $item['itemLength']       ?? null;
            $height      = $item['itemHeight']       ?? null;
            $width       = $item['itemWidth']        ?? null;
            $weight      = $item['itemWeight']       ?? null;
            $qty         = $item['itemQty']          ?? null;
            $qtyPerPeice = $item['itemQtyPerPeice']  ?? null;
            $priority    = $item['itemShpPriority']  ?? null;
            $price       = $item['price'];
            $priceMasure = $item['weightCBM'];

            $common = [
                $id,
                $Name, $description, $unit,
                $length, $height, $width, $weight,
                $qty, $qtyPerPeice, $storage, $priority, $price, $priceMasure
            ];

            if (!empty($item['itemID'])) {
                $itemID = (int)$item['itemID'];

                // Check if the item is in transportation or shipping container
                $stmtCheckItem = $conn->prepare("SELECT COUNT(*) FROM shippingItems WHERE shiItem=? and shiShippingID is not NULL");
                $stmtCheckItem->execute([$itemID]);
                $itemInShipping = $stmtCheckItem->fetchColumn();

                if ($itemInShipping > 0) {
                    throw new Exception(
                        "Item ID $itemID is in a shipping container and cannot be updated."
                    );
                }

                // Existing item
                $common[] = $item['itemID'];
                $stmtUpdateItem->execute($common);
                $stmtUpdateShippingItem->execute([$priceMasure === 'weight' ? $price : 0, $priceMasure === 'cbm' ? $price : 0, date('Y-m-d H:i:s'), $item['itemID']]);
            }
        }

        $conn->commit();

        $value->generateUserActivityLog(
            $user,
            "Items Updated",
            "Receiving ID: $id, From Customer ID: $personal, By Referal Code: $referalCode"
        );

        $addResult = getReceivingWithItems($id);

        echo json_encode([
            "msg"  => "success",
            "data" => $addResult
        ]);

    } catch (\Throwable $th) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        http_response_code(500);
        echo json_encode([
            'msg'   => 'failed',
            'error' => $th->getMessage(),
            'line'  => $th->getLine(),
            'file'  => $th->getFile(),
        ], JSON_PRETTY_PRINT);
    }
}

function deleteItem(){
    global $conn, $value;
    
    $data = json_decode(file_get_contents("php://input"), true);
    
    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(["msg" => "failed", "error" => "Invalid or missing JSON body"]);
        return;
    }

    $user = $data['user'] ?? null;
    $id   = $data['itemID'] ?? null;

    if (!$id) {
        http_response_code(400);
        echo json_encode(["msg" => "failed", "error" => "item ID is required"]);
        return;
    }

    try {
        $conn->beginTransaction();

        // Check if the item is in transportation or shipping container
        $stmtCheckItem = $conn->prepare("SELECT COUNT(*) FROM shippingItems WHERE shiItem=? and shiShippingID is not NULL");
        $stmtCheckItem->execute([$id]);
        $itemInShipping = $stmtCheckItem->fetchColumn();

        if ($itemInShipping > 0) {
            http_response_code(400);
            echo json_encode(["msg" => "onboard", "error" => "Item is in a shipping container and cannot be deleted"]);
            return;
        }

        // Delete items associated with the receiving
        $stmtDeleteItems = $conn->prepare("DELETE FROM items WHERE itemID=?");
        $stmtDeleteItems->execute([$id]);

        $stmtDeleteShippingItems = $conn->prepare("DELETE FROM shippingItems WHERE shiItem=?");
        $stmtDeleteShippingItems->execute([$id]);

        $conn->commit();

        $value->generateUserActivityLog(
            $user,
            "Items Deleted",
            "Item ID: $id"
        );

        echo json_encode([
            "msg"  => "success",
            "itemID" => (int)$id
        ]);

    } catch (\Throwable $th) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        http_response_code(500);
        echo json_encode([
            'msg'   => 'failed',
            'error' => $th->getMessage(),
            'line'  => $th->getLine(),
            'file'  => $th->getFile(),
        ], JSON_PRETTY_PRINT);
    }
}

?>