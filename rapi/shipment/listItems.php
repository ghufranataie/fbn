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
            case when si.shiID is null then 'Godown' else s.shpContainerNo end as Status
            from items i
        left join shippingItems si on si.shiItem = i.itemID
        left join shippings s on s.shpID = si.shiShippingID where i.itemHeader = ?");

        if(isset($_GET['id'])){
            $stmtGetReceivings = $conn->prepare("SELECT r.itrID as receivingNo, p.perID, concat(p.perName, ' ', p.perLastName) as fullName,  
                case when r.itrReferalCode is null or r.itrReferalCode ='' then p.perCode else r.itrReferalCode end as customerCode, s.stgName, s.stgID, r.itrRemarks, r.itrEntryDate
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
            case when r.itrReferalCode is null or r.itrReferalCode ='' then p.perCode else r.itrReferalCode end as customerCode, s.stgName, s.stgID, r.itrRemarks, r.itrEntryDate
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


?>