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
    case 'GET':    getExpenses();    break;
    case 'POST':   addExpenses();    break;
    case 'PUT':    updateExpenses(); break;
    case 'DELETE': deleteExpenses(); break;
    default:
        http_response_code(405);
        header('Allow: GET, POST, PUT, DELETE, OPTIONS');
        echo json_encode(["message" => "Method Not Allowed"]);
        break;
}

function getExpenses(){
    global $conn, $value;
    try {

        $sql = "SELECT i.itemID, i.itemName, i.itemDescription, i.itemUnit, i.itemQty, i.itemQtyPerPeice, i.itemWeight, i.itemWeight*i.itemQty as totalWeight,
                round(((i.itemLength*i.itemHeight*i.itemWidth)/1000000),3) as unitCBM,
                round(((i.itemLength*i.itemHeight*i.itemWidth)/1000000)*i.itemQty,3) as totalCBM,
                i.itemHeader as receivingNo,
                p.perID, concat(p.perName, ' ', p.perLastname) as fullName,
                case when ir.itrReferalCode IS NULL or ir.itrReferalCode='' then p.perCode else ir.itrReferalCode end as customerCode,
                s.stgID, s.stgName, si.shiCBMPrice, si.shiWeightPrice, si.shiExtraCharges
            FROM items i
            LEFT JOIN shippingItems si ON si.shiItem = i.itemID
            JOIN itemReceiving ir ON ir.itrID = i.itemHeader
            JOIN personal p ON p.perID = ir.itrCustomer
            JOIN storages s on s.stgID = i.itemStorage
            WHERE si.shiShippingID IS NULL";
        
        

        if(isset($_GET['input']) && !empty($_GET['input'])){
            $stmtGetItems = $conn->prepare($sql . " 
                AND (
                    i.itemName LIKE :itemName
                    OR ir.itrID = :input
                    OR ir.itrReferalCode = :input
                    OR p.perCode = :input
                )");
            $stmtGetItems->execute([':itemName' => '%' . $_GET['input'] . '%', ':input' => $_GET['input']]);
            $items = $stmtGetItems->fetchALL(PDO::FETCH_ASSOC);

            $stmtGetItemRate = $conn->prepare("SELECT shiWeightPrice, shiCBMPrice, shiExtraCharges FROM shippingItems WHERE shiItem = :itemID");
            $stmtGetItemRate->bindParam(':itemID', $itemID, PDO::PARAM_INT);
        
            echo json_encode($items, JSON_PRETTY_PRINT);
        
        }else{
            $stmtGetItems = $conn->prepare("$sql");
            $stmtGetItems->execute();
            $items = $stmtGetItems->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode($items, JSON_PRETTY_PRINT);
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

function addExpenses(){
    global $conn, $value;

    $data = json_decode(file_get_contents("php://input"), true);

    $user         = $data['user'] ?? null;
    $shippingID   = $data['shippingID'] ?? null;
    $amount       = $data['amount'] ?? null;
    $account      = $data['account'] ?? null;
    $narration    = $data['narration'] ?? "Payment for shipment item";


    if (!$user || !$shippingID || !$account || !is_numeric($amount) || $amount <= 0) {
        http_response_code(400);
        echo json_encode([
            "msg" => "missing",
            "error" => "missing_or_invalid_fields"
        ]);
        return;
    }
    
    $valueGL = 20202028;
    $sPayType = "OUT";
    $type = "TRPT";
    $entryDateTime = date("Y-m-d H:i:s");
    $accCcy = $value->getAccountDetails($account, 'actCurrency');
    $userResult = $value->getUserDetails($user);
    $branch = $userResult['usrBranch'];
    $usrID  = $userResult['usrID'];
    $trnRef = $value->generateTrnRef($branch, $type);
    $brclimit   = $value->getBranchAuthLimit($branch, $accCcy);
    $localCcy = $value->getLocalCurrency();

    if ($accCcy != $localCcy) {
        echo json_encode(["msg" => "Currency Mismatch", "error" => "account_currency_mismatch"], JSON_PRETTY_PRINT);
        return;
    }

    $accStatus = null;
    $acclimit  = null;
    if ($account < 600000) {
        $accStatus = $value->getAccountDetails($account, 'actStatus');
        $acclimit  = $value->checkForAccountLimit($account, $amount);

        // Check account limit for the transaction amount and account status before proceeding with the transaction
        if ($acclimit != 1) {
            echo json_encode(["msg" => "over limit"], JSON_PRETTY_PRINT);
            return;
        }
        if ($accStatus != 1) {
            echo json_encode(["msg" => "blocked"], JSON_PRETTY_PRINT);
            return;
        }
    }

    if ($amount <= $brclimit) {
        $authUser  = $usrID;
        $stateText = "Authorized";
        $status    = 1;
    } else {
        $authUser  = NULL;
        $stateText = "Pending";
        $status    = 0;
    }


    try {
        $stmtAddTransaction = $conn->prepare("INSERT INTO transactions (trnReference, trnType, trnStatus, trnStateText, trnMaker, trnAuthorizer, trnEntryDate) VALUES (?,?,?,?,?,?,?)");
        $stmtAddTrnDetails = $conn->prepare("INSERT INTO trnDetails (trdReference, trdCcy, trdBranch, trdAccount, trdDrCr, trdAmount, trdNarration, trdEntryDate) VALUES (?,?,?,?,?,?,?,?)");
        $stmtAddShippingPayRef = $conn->prepare("INSERT INTO shippingPayments (sPayShipping, sPayTrnReference, sPayType, sPayAccount) VALUES (?, ?, ?, ?)");

        $conn->beginTransaction();

        

        $stmtAddTransaction->execute([$trnRef, $type, $status, $stateText, $usrID, $authUser, $entryDateTime]);
        $stmtAddTrnDetails->execute([$trnRef, $accCcy, $branch, $valueGL, 'Dr', $amount, $narration, $entryDateTime]);
        $stmtAddTrnDetails->execute([$trnRef, $accCcy, $branch, $account, 'Cr', $amount, $narration, $entryDateTime]);
        $stmtAddShippingPayRef->execute([$shippingID, $trnRef, $sPayType, $account]);

        $conn->commit();
        

        echo json_encode(["msg" => "success", "trnReference" => $trnRef, "status" => $stateText], JSON_PRETTY_PRINT);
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