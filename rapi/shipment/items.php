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


function getReceivingWithItems($id) {
    global $conn;

    try {
        $stmtGetItems = $conn->prepare("
            SELECT
                i.itemID,
                i.itemName,
                i.itemDescription,
                i.itemUnit,
                i.itemLength,
                i.itemHeight,
                i.itemWidth,
                i.itemWeight,
                i.itemCategory,
                i.itemQty,
                i.itemQtyPerPeice,
                ROUND(
                    ((i.itemLength * i.itemHeight * i.itemWidth) / 1000000), 4
                ) AS CBM,
                ROUND(
                    ((i.itemLength * i.itemHeight * i.itemWidth) / 1000000) * i.itemQty, 4
                ) AS totalCBM,
                CASE
                    WHEN si.shiID IS NULL THEN 'Godown'
                    ELSE s.shpContainerNo
                END AS Status
            FROM items i
            LEFT JOIN shippingItems si ON si.shiItem = i.itemID
            LEFT JOIN shippings s ON s.shpID = si.shiShippingID
            WHERE i.itemHeader = ?
        ");

        $stmtGetReceiving = $conn->prepare("
            SELECT
                r.itrID AS receivingNo,
                p.perID,
                CONCAT(p.perName, ' ', p.perLastName) AS fullName,
                CASE
                    WHEN r.itrReferalCode IS NULL OR r.itrReferalCode = ''
                    THEN p.perCode
                    ELSE r.itrReferalCode
                END AS customerCode,
                s.stgName,
                r.itrRemarks,
                s.stgID
            FROM itemReceiving r
            JOIN personal p ON p.perID = r.itrCustomer
            JOIN storages s ON s.stgID = r.itrStorage
            WHERE r.itrID = ?
        ");

        $stmtGetReceiving->execute([$id]);
        $receiving = $stmtGetReceiving->fetch(PDO::FETCH_ASSOC);

        // Receiving header does not exist.
        if (!$receiving) {
            return null;
        }

        $stmtGetItems->execute([$id]);
        $receiving['items'] = $stmtGetItems->fetchAll(PDO::FETCH_ASSOC);

        return $receiving;

    } catch (Throwable $th) {
        throw $th;
    }
}


function getItem(){
    global $conn, $value;
    try {
        $stmtGetItems = $conn->prepare("SELECT itemID, itemName, itemDescription, itemUnit, itemLength, itemHeight, itemWidth, itemWeight, itemCategory, itemQty, itemQtyPerPeice, 
            round(((i.itemLength*i.itemHeight*i.itemWidth)/1000000),4) as CBM,
            round(((i.itemLength*i.itemHeight*i.itemWidth)/1000000) * i.itemQty,4) as 'totalCBM',
            case when si.shiID is null then 'Godown' else s.shpContainerNo end as Status
            from items i
        left join shippingItems si on si.shiItem = i.itemID
        left join shippings s on s.shpID = si.shiShippingID where i.itemHeader = ?");

        if(isset($_GET['id'])){
            $stmtGetReceivings = $conn->prepare("SELECT r.itrID as receivingNo, p.perID, concat(p.perName, ' ', p.perLastName) as fullName,  
                case when r.itrReferalCode is null or r.itrReferalCode ='' then p.perCode else r.itrReferalCode end as customerCode, s.stgName, s.stgID
                from itemReceiving r
                join personal p on p.perID = r.itrCustomer
                join storages s on s.stgID = r.itrStorage where r.itrID = ?");
            $stmtGetReceivings->execute([$_GET['id']]);
            $receivings = $stmtGetReceivings->fetch(PDO::FETCH_ASSOC);

            $stmtGetItems->execute([$_GET['id']]);
            $receivings['items'] = $stmtGetItems->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode($receivings, JSON_PRETTY_PRINT);
        
        }else{
            $stmtGetReceivings = $conn->prepare("SELECT r.itrID as receivingNo, p.perID, concat(p.perName, ' ', p.perLastName) as fullName,  
            case when r.itrReferalCode is null or r.itrReferalCode ='' then p.perCode else r.itrReferalCode end as customerCode, s.stgName, s.stgID
                from itemReceiving r
                join personal p on p.perID = r.itrCustomer
                join storages s on s.stgID = r.itrStorage order by r.itrID DESC");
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
        $stmtUpdateReceiving = $conn->prepare(
            "UPDATE itemReceiving 
             SET itrCustomer=?, itrReferalCode=?, itrStorage=?, itrRemarks=?, itrEntryDate=? 
             WHERE itrID=?"
        );
        $stmtUpdateReceiving->execute([$personal, $referalCode, $storage, $remarks, $entryDate, $id]);

        // 2) Existing rows → UPDATE
        $stmtUpdateItem = $conn->prepare(
            "UPDATE items 
             SET itemHeader=?, itemName=?, itemDescription=?, itemUnit=?, 
                 itemLength=?, itemHeight=?, itemWidth=?, itemWeight=?, 
                 itemQty=?, itemQtyPerPeice=?, itemUpdatedAt=NOW() 
             WHERE itemID=?"
        );

        // 3) New rows (no itemID) → INSERT
        $stmtInsertItem = $conn->prepare(
            "INSERT INTO items 
                (itemHeader, itemName, itemDescription, itemUnit, itemLength, itemHeight,
                 itemWidth, itemWeight, itemQty, itemQtyPerPeice, itemEntryDate, itemUpdatedAt)
             VALUES (?,?,?,?,?,?,?,?,?,?,NOW(),NOW())"
        );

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

            $common = [
                $id,
                $Name, $description, $unit,
                $length, $height, $width, $weight,
                $qty, $qtyPerPeice,
            ];

            if (empty($item['itemID'])) {
                // New item added during edit
                $stmtInsertItem->execute($common);
            } else {
                // Existing item
                $common[] = $item['itemID'];
                $stmtUpdateItem->execute($common);
            }
        }

        $conn->commit();

        $value->generateUserActivityLog(
            $user,
            "Items Updated",
            "Receiving ID: $id, From Customer ID: $personal, By Referal Code: $referalCode"
        );

        $addResult = getReceivingWithItems($id);

        if ($addResult === null) {
            throw new Exception("Updated receiving record could not be retrieved.");
        }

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
        $stmtCheckItem = $conn->prepare("SELECT COUNT(*) FROM shippingItems WHERE shiItem=?");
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