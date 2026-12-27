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

function getItem() {
    global $conn, $value;

    
    
    if (!isset($_GET['input']) || trim($_GET['input']) === '') {
        http_response_code(400);
        echo json_encode([
            "msg" => "Bad Request: 'input' parameter is required"
        ]);
        return;
    }
    

    $id = trim($_GET['input']);
    $stmtCont = $conn->prepare("SELECT * FROM shippings where shpID = :input or shpContainerNo = :input or shpSequenceNo = :input limit 1");
    $stmtCont->execute([':input' => $id]);
    $result = $stmtCont->fetch(PDO::FETCH_ASSOC);
    
    if (!$result) {
        http_response_code(404);
        echo json_encode([
            "msg" => "Not Found"
        ]);
        return;
    }
    $shpID = $result['shpID'];

    $stmtGetTotal = $conn->prepare("SELECT sum(case when sp.sPayType='in' and td.trdDrCr = 'Dr' then trdAmount else 0 end) as totalRent,
        sum(case when sp.sPayType='out' and td.trdDrCr = 'Cr' then trdAmount else 0 end) as totalExpense
        from shippingPayments sp
        join transactions t on t.trnReference = sp.sPayTrnReference
        join trnDetails td on td.trdReference = t.trnReference
        where sp.sPayShipping = :shpId");
    $stmtGetTotal->execute([':shpId' => $shpID]);
    $totalResult = $stmtGetTotal->fetch(PDO::FETCH_ASSOC);
    $result['totalRent'] = $totalResult['totalRent'] ?? "0.00";
    $result['totalExpense'] = $totalResult['totalExpense'] ?? "0.00";

    $stmtContItems = $conn->prepare("SELECT si.shiID, si.shiShippingID, si.shiItem, 
        p.perID, concat(p.perName, ' ', p.perLastName) as fullName, p.perPhone,
        case when ir.itrReferalCode is null or ir.itrReferalCode ='' then p.perCode else ir.itrReferalCode end as customerCode,
        i.itemName, i.itemDescription, i.itemUnit, i.itemQty,i.itemWeight,
        round(i.itemWeight/((i.itemLength*i.itemHeight*i.itemWidth)/1000000),3) as weightAvg,
        round((i.itemLength*i.itemHeight*i.itemWidth)/1000000,3) as unitCBM,
        round(((i.itemLength*i.itemHeight*i.itemWidth)/1000000) * i.itemQty,3) as totalCBM,
        si.shiWeightPrice, si.shiCBMPrice, si.shiExtraCharges,
        case when si.shiCBMPrice>0 then si.shiCBMPrice+si.shiExtraCharges else si.shiWeightPrice+si.shiExtraCharges end as totalRent,
        si.shiPayReference, sp.sPayTrnReference, sp.sPayAccount, i.itemStatus
    from shippingItems si
    join items i on i.itemID = si.shiItem
    left join shippingPayments sp on sp.sPayID = si.shiPayReference
    join itemReceiving ir on ir.itrID = i.itemHeader
    join personal p on p.perID = ir.itrCustomer
    where si.shiShippingID is not null and si.shiShippingID = :shpId");
    $stmtContItems->execute([':shpId' => $shpID]);

    $resultItems = $stmtContItems->fetchAll(PDO::FETCH_ASSOC);
    $result['items'] = $resultItems;
    echo json_encode($result, JSON_PRETTY_PRINT);
}

function addItem() {
    global $conn, $value;
    $data = json_decode(file_get_contents("php://input"), true);

    if (!is_array($data)) {
        echo json_encode(["msg" => "failed", "error" => "invalid_json"], JSON_PRETTY_PRINT);
        return;
    }

    $user               = $data['user']   ?? null;
    $shpID              = $data['shpID']   ?? null;
    $itemID             = $data['itemID']   ?? null;
    $account            = $data['accountNo']   ?? null;
    $requestedQty       = $data['itemQty']    ?? null;
    $cbm                = $data['cbm']    ?? null;
    $weight             = $data['weight'] ?? null;
    $ratePerCbm         = $data['ratePerCbm'] ?? null;
    $ratePerWeight      = $data['ratePerWeight'] ?? null;
    $extraCharges       = $data['extraCharges'] ?? null;


    $amount = 0;
    if($ratePerCbm > 0) {
        $amount = $ratePerCbm * $cbm + $extraCharges;
    } else {
        $amount = $ratePerWeight * $weight + $extraCharges;
    }
   
    
    $valueGL = 20202028;
    $sPayType = "IN";
    $type = "TRPT";
    $narration = "Payment for shipment item";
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
            $conn->rollBack();
            echo json_encode(["msg" => "over limit"], JSON_PRETTY_PRINT);
            return;
        }
        if ($accStatus != 1) {
            $conn->rollBack();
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

        $stmtCheckItemInShipping = $conn->prepare("SELECT Count(*) FROM shippingItems where shiShippingID is not null and shiItem = ?");
        $stmtCheckItemInShipping->execute([$itemID]);
        $result = $stmtCheckItemInShipping->fetchColumn();
        if($result > 0) {
            echo json_encode(["msg" => "failed", "error" => "item_already_in_shipping"], JSON_PRETTY_PRINT);
            return;
        }


        $conn->beginTransaction();

        $stmtValidateItem = $conn->prepare("SELECT * FROM items where itemID = ?");
        $stmtValidateItem->execute([$itemID]);
        $itemResult = $stmtValidateItem->fetch(PDO::FETCH_ASSOC);
        $itemQty = $itemResult['itemQty'];

        $stmtAddTransaction = $conn->prepare("INSERT INTO transactions (trnReference, trnType, trnStatus, trnStateText, trnMaker, trnAuthorizer, trnEntryDate) VALUES (?,?,?,?,?,?,?)");
        $stmtAddTrnDetails = $conn->prepare("INSERT INTO trnDetails (trdReference, trdCcy, trdBranch, trdAccount, trdDrCr, trdAmount, trdNarration, trdEntryDate) VALUES (?,?,?,?,?,?,?,?)");
        $stmtAddShippingPayRef = $conn->prepare("INSERT INTO shippingPayments (sPayShipping, sPayTrnReference, sPayType, sPayAccount) VALUES (?, ?, ?, ?)");
        $stmtUpdateItemToShipping = $conn->prepare("UPDATE shippingItems SET shiShippingID = ?, shiWeightPrice = ?, shiCBMPrice = ?, shiExtraCharges = ?, shiPayReference = ?, shiUpdatedAt = ? WHERE shiItem = ?");


        if($requestedQty > $itemQty) {
            $conn->rollBack();
            echo json_encode(["msg" => "failed", "error" => "quantity exceedsavailable"], JSON_PRETTY_PRINT);
            return;

        }elseif($requestedQty < $itemQty) {
            // If the requested quantity is less than the available quantity, we will create a new item with the requested quantity and update the original item with the remaining quantity.
            $stmtSeperateItem = $conn->prepare("INSERT into items (itemName, itemDescription, itemUnit, itemQty, itemWeight, itemLength, itemHeight, itemWidth, itemCategory, itemQtyPerPeice, itemEntryDate, itemUpdatedAt, itemStatus, itemHeader, itemStorage, itemPriority)
            SELECT itemName, itemDescription, itemUnit, :qty, itemWeight, itemLength, itemHeight, itemWidth, itemCategory, itemQtyPerPeice, now(), now(), itemStatus, itemHeader, itemStorage, itemPriority
            FROM items WHERE itemID = :itemID");
            $stmtSeperateItem->execute([':qty' => $requestedQty, ':itemID' => $itemID]);
            $newItemID = $conn->lastInsertId();

            $stmtAddItemToShipping = $conn->prepare("INSERT INTO shippingItems (shiItem, shiWeightPrice, shiCBMPrice, shiExtraCharges) VALUES (?, ?, ?, ?)");
            $stmtAddItemToShipping->execute([$newItemID, $ratePerWeight, $ratePerCbm, $extraCharges]);

            // Update the original item with the remaining quantity
            $stmtUpdateQuantity = $conn->prepare("UPDATE items SET itemQty = itemQty - :qty, itemUpdatedAt = now() WHERE itemID = :itemID");
            $stmtUpdateQuantity->execute([':qty' => $requestedQty, ':itemID' => $itemID]);



            







            // Create a new transaction for the new item
            $stmtAddTransaction->execute([$trnRef, $type, $status, $stateText, $usrID, $authUser, $entryDateTime]);
            $stmtAddTrnDetails->execute([$trnRef, $accCcy, $branch, $valueGL, "Cr", $amount, $narration, $entryDateTime]);
            $stmtAddTrnDetails->execute([$trnRef, $accCcy, $branch, $account, "Dr", $amount, $narration, $entryDateTime]);

            // Add a new shipping payment reference for the new item
            $stmtAddShippingPayRef->execute([$shpID, $trnRef, $sPayType, $account]);
            $sPayID = $conn->lastInsertId();

            $stmtUpdateItemToShipping->execute([$shpID, $ratePerWeight, $ratePerCbm, $extraCharges, $sPayID, $entryDateTime, $itemID]);
        }else{
            // If the requested quantity is equal to the available quantity, we will proceed with the transaction for the existing item
            $stmtAddTransaction->execute([$trnRef, $type, $status, $stateText, $usrID, $authUser, $entryDateTime]);
            $stmtAddTrnDetails->execute([$trnRef, $accCcy, $branch, $valueGL, "Cr", $amount, $narration, $entryDateTime]);
            $stmtAddTrnDetails->execute([$trnRef, $accCcy, $branch, $account, "Dr", $amount, $narration, $entryDateTime]);

            // Add a new shipping payment reference for the existing item
            $stmtAddShippingPayRef->execute([$shpID, $trnRef, $sPayType, $account]);
            $sPayID = $conn->lastInsertId();

            // Update the existing item with the shipping details
            $stmtUpdateItemToShipping->execute([$shpID, $ratePerWeight, $ratePerCbm, $extraCharges, $sPayID, $entryDateTime, $itemID]);
        }
        
        $narration = generateTrnNarration($shpID, $account);
        $stmtUpdateTrnDetails = $conn->prepare("UPDATE trnDetails SET trdNarration = ? where trdReference = ?");
        $stmtUpdateTrnDetails->execute([$narration, $trnRef]);

        $conn->commit();

        $value->generateUserActivityLog(
            $user,
            $type,
            "$trnRef,\n$account,\n$amount-$accCcy"
        );

        echo json_encode([
            "msg" => "success",
            "trnRef" => $trnRef
        ]);

    } catch (\Throwable $th) {
        $conn->rollBack();
        echo json_encode([
            'msg'   => 'failed',
            'error' => $th->getMessage(),
            'line'  => $th->getLine(),
            'file'  => $th->getFile(),
        ], JSON_PRETTY_PRINT);
    }
}

function updateItem() {
    global $conn, $value;
    $data = json_decode(file_get_contents("php://input"), true);

    if (!is_array($data)) {
        echo json_encode(["msg" => "failed", "error" => "invalid_json"], JSON_PRETTY_PRINT);
        return;
    }

    $user               = $data['user']   ?? null;
    $shpItemID          = $data['shpItmId']   ?? null;
    $shpID              = $data['shpID']   ?? null;
    $itemDescription    = $data['itemDescription']   ?? null;
    $newAccount         = $data['accountNo']   ?? null;
    $qty                = $data['qty']    ?? null;
    $cbm                = $data['cbm']    ?? null;
    $weight             = $data['weight'] ?? null;
    $ratePerCbm         = $data['ratePerCbm'] ?? null;
    $ratePerWeight      = $data['ratePerWeight'] ?? null;
    $extraCharges       = $data['extraCharges'] ?? null;

    if($ratePerCbm > 0) {
        $amount = $ratePerCbm * $cbm + $extraCharges;
    } else {
        $amount = $ratePerWeight * $weight + $extraCharges;
    }
   
    
    $valueGL = 20202020;
    $sPayType = "IN";
    $type = "TRPT";
    $narration = "Payment for shipment item $itemDescription";
    $entryDateTime = date("Y-m-d H:i:s");
    $accCcy = $value->getAccountDetails($newAccount, 'actCurrency');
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
    if ($newAccount < 600000) {
        $accStatus = $value->getAccountDetails($newAccount, 'actStatus');
        $acclimit  = $value->checkForAccountLimit($newAccount, $amount);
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
        $conn->beginTransaction();

        if ($acclimit != 1) {
            echo json_encode(["msg" => "over limit"], JSON_PRETTY_PRINT);
            return;
        }
        if ($accStatus != 1) {
            echo json_encode(["msg" => "blocked"], JSON_PRETTY_PRINT);
            return;
        }

        // Get the old account number and pay reference for the item before updated
        $stmtGetItem = $conn->prepare("SELECT * FROM shippingItems si join shippingPayments sp on sp.sPayId = si.shiPayReference WHERE si.shiItem = :shpItmId");
        $stmtGetItem->execute([':shpItmId' => $shpItemID]);
        $item = $stmtGetItem->fetch(PDO::FETCH_ASSOC);
        $oldAccount = $item['accountNo'];
        $payTrnReference = $item['sPayTrnReference'];
        $payRefID = $item['sPayId'];


        // Check to get pay reference if there is other items associated with the new account for the same shipment before updating the Item. If there is, we will use the existing pay reference instead of creating a new one.
        $stmtCheckPayRef = $conn->prepare("SELECT sPayReference FROM shippingItems WHERE shiShipment = :shpId AND shiAccount = :accountNo AND sPayReference IS NOT NULL LIMIT 1");
        $stmtCheckPayRef->execute([':shpId' => $shpID, ':accountNo' => $newAccount]);
        $existingPayRef = $stmtCheckPayRef->fetchColumn();

        // If there is no existing pay reference, we will create a new one. If there is, we will update the transaction details for the new account.
        if(!$existingPayRef) {
            // If there is no existing pay reference, we will create a new one
            $stmtTrn = $conn->prepare("INSERT INTO transactions (trnReference, trnType, trnStatus, trnStateText, trnMaker, trnAuthorizer, trnEntryDate) 
            VALUES (?,?,?,?,?,?,?)");
            $stmtTrn->execute([$trnRef, $type, $status, $stateText, $usrID, $authUser, $entryDateTime]);

            $stmtTrnDetails = $conn->prepare("INSERT INTO trnDetails (trdReference, trdCcy, trdBranch, trdAccount, trdDrCr, trdAmount, trdNarration, trdEntryDate) 
            VALUES (?,?,?,?,?,?,?,?)");
            $stmtTrnDetails->execute([$trnRef, $accCcy, $branch, $valueGL, "Cr", $amount, $narration, $entryDateTime]);
            $stmtTrnDetails->execute([$trnRef, $accCcy, $branch, $newAccount, "Dr", $amount, $narration, $entryDateTime]);

            // Insert into shippingPayments table
            $stmtPay = $conn->prepare("INSERT INTO shippingPayments (sPayShipping, sPayTrnReference, sPayType) 
            VALUES (?, ?, ?)");
            $stmtPay->execute([$shpID, $trnRef, $sPayType]);
            $existingPayRef = $conn->lastInsertId();

            // Update the shipment item with the new details
            $stmtUpdateItem = $conn->prepare("UPDATE shippingItems SET shiDescription=?, shiAccount=?, shiQty=?, shiCbm=?, shiWeight=?, shiRatePerCbm=?, shiRatePerWeight=?, shiExtraCharges=?, shiStatus=?, sPayReference=? WHERE shiItem=?");
            $stmtUpdateItem->execute([$itemDescription, $newAccount, $qty, $cbm, $weight, $ratePerCbm, $ratePerWeight, $extraCharges, $status, $existingPayRef, $shpItemID]);
        }else {
            // Get the total amount for the New Account
            $stmtGetTotalAmount = $conn->prepare("SELECT SUM(CASE WHEN ratePerCbm > 0 THEN (ratePerCbm * cbm) + extraCharges ELSE (ratePerWeight * weight) + extraCharges END) AS totalAmount FROM shipmentItemsTbl WHERE shpId = :shpId AND accountNo = :accountNo");
            $stmtGetTotalAmount->execute([':shpId' => $shpID, ':accountNo' => $newAccount]);
            $newTotalAmount = $stmtGetTotalAmount->fetchColumn();

            // Update the transaction details for the New Account
            $stmtUpdateTrnDetails = $conn->prepare("UPDATE trnDetails SET trdAmount = :totalAmount WHERE trdReference = :trnRef AND trdAccount = :accountNo");
            $stmtUpdateTrnDetails->execute([':totalAmount' => $newTotalAmount, ':trnRef' => $payTrnReference, ':accountNo' => $newAccount]);
            $stmtUpdateTrnDetails->execute([':totalAmount' => $newTotalAmount, ':trnRef' => $payTrnReference, ':accountNo' => $valueGL]);
            
            // Update the shipment item with the new details
            $stmtUpdateItem = $conn->prepare("UPDATE shipmentItemsTbl SET itemDescription=?, accountNo=?, qty=?, cbm=?, weight=?, ratePerCbm=?, ratePerWeight=?, extraCharges=?, status=?, payReference=? WHERE shpItmId=?");
            $stmtUpdateItem->execute([$itemDescription, $newAccount, $qty, $cbm, $weight, $ratePerCbm, $ratePerWeight, $extraCharges, $status, $existingPayRef, $shpItemID]);
        }
        
        // Check if the old account has any other items associated with the same shipment. If not, we will delete the transaction details for the old account.
        $stmtCheckOldAccount = $conn->prepare("SELECT COUNT(*) FROM shipmentItemsTbl WHERE shpId = :shpId AND accountNo = :accountNo");
        $stmtCheckOldAccount->execute([':shpId' => $shpID, ':accountNo' => $oldAccount]);
        $oldAccountCount = $stmtCheckOldAccount->fetchColumn();
        
        if($oldAccountCount == 0) {
            $stmtDeleteTrnDetails = $conn->prepare("DELETE FROM trnDetails WHERE trdReference = :trnRef");
            $stmtDeleteTrnDetails->execute([':trnRef' => $payTrnReference]);

            $stmtDeleteShippingPayments = $conn->prepare("DELETE FROM shippingPayments WHERE sPayId = :payRefId");
            $stmtDeleteShippingPayments->execute([':payRefId' => $payRefID]);
        }else {
            // If the old account still has other items, we will update the transaction details for the old account
            $stmtGetOldTotalAmount = $conn->prepare("SELECT SUM(CASE WHEN ratePerCbm > 0 THEN (ratePerCbm * cbm) + extraCharges ELSE (ratePerWeight * weight) + extraCharges END) AS totalAmount FROM shipmentItemsTbl WHERE shpId = :shpId AND accountNo = :accountNo");
            $stmtGetOldTotalAmount->execute([':shpId' => $shpID, ':accountNo' => $oldAccount]);
            $oldTotalAmount = $stmtGetOldTotalAmount->fetchColumn();

            $stmtUpdateOldTrnDetails = $conn->prepare("UPDATE trnDetails SET trdAmount = :totalAmount WHERE trdReference = :trnRef AND trdAccount = :accountNo");
            $stmtUpdateOldTrnDetails->execute([':totalAmount' => $oldTotalAmount, ':trnRef' => $payTrnReference, ':accountNo' => $oldAccount]);
            $stmtUpdateOldTrnDetails->execute([':totalAmount' => $oldTotalAmount, ':trnRef' => $payTrnReference, ':accountNo' => $valueGL]);
            $trnRef = $payTrnReference; // Use the existing transaction reference for the old account
        }

        

        $narration = generateTrnNarration($shpID, $newAccount);
        $stmtUpdateTrnDetails = $conn->prepare("UPDATE trnDetails SET trdNarration = ? where trdReference = ?");
        $stmtUpdateTrnDetails->execute([$narration, $trnRef]);

        $value->generateUserActivityLog(
            $user,
            $type,
            "$trnRef,\n$newAccount,\n$amount-$accCcy"
        );

        $conn->commit();

        echo json_encode([
            "msg" => "success",
            "trnRef" => $trnRef
        ]);

    } catch (\Throwable $th) {
        $conn->rollBack();
        echo json_encode([
            'msg'   => 'failed',
            'error' => $th->getMessage(),
            'line'  => $th->getLine(),
            'file'  => $th->getFile(),
        ], JSON_PRETTY_PRINT);
    }
}

function deleteItem() {
    global $conn, $value;
    $data = json_decode(file_get_contents("php://input"), true);
    $user = $data['user'] ?? null;
    $shpID = $data['shpID'] ?? null;
    $shpItemID = $data['shiItemID'] ?? null;

    $userResult = $value->getUserDetails($user);
    $branch = $userResult['usrBranch'];
    $usrID  = $userResult['usrID'];

    try {
        $conn->beginTransaction();

        // Get the old account number and pay reference for the item before updated
        $stmtGetItem = $conn->prepare("SELECT * FROM shipmentItemsTbl si join shippingPayments sp on sp.sPayId = si.payReference WHERE si.shiItemID = :shiItemID");
        $stmtGetItem->execute([':shiItemID' => $shpItemID]);
        $item = $stmtGetItem->fetch(PDO::FETCH_ASSOC);
        $account = $item['accountNo'];
        $payTrnReference = $item['sPayTrnReference'];
        $payRefID = $item['sPayId'];

        $itemText = implode(', ', array_values($item));

        // Delete the shipment item
        $stmtDeleteItem = $conn->prepare("DELETE FROM shipmentItemsTbl WHERE shiItemID = ?");
        $stmtDeleteItem->execute([$shpItemID]);

        // Check if the account has any other items associated with the same shipment. If not, we will delete the transaction details for the account.
        $stmtCheckAccount = $conn->prepare("SELECT COUNT(*) FROM shipmentItemsTbl WHERE shpId = :shpId AND accountNo = :accountNo");
        $stmtCheckAccount->execute([':shpId' => $shpID, ':accountNo' => $account]);
        $accountCount = $stmtCheckAccount->fetchColumn();

        if($accountCount > 0){
            // If the account still has other items, we will update the transaction details for the account
            $stmtGetTotalAmount = $conn->prepare("SELECT SUM(CASE WHEN ratePerCbm > 0 THEN (ratePerCbm * cbm) + extraCharges ELSE (ratePerWeight * weight) + extraCharges END) AS totalAmount FROM shipmentItemsTbl WHERE shpId = :shpId AND accountNo = :accountNo");
            $stmtGetTotalAmount->execute([':shpId' => $shpID, ':accountNo' => $account]);
            $totalAmount = $stmtGetTotalAmount->fetchColumn();

            $stmtUpdateTrnDetails = $conn->prepare("UPDATE trnDetails SET trdAmount = :totalAmount WHERE trdReference = :trnRef AND trdAccount = :accountNo");
            $stmtUpdateTrnDetails->execute([':totalAmount' => $totalAmount, ':trnRef' => $payTrnReference, ':accountNo' => $account]);
            $stmtUpdateTrnDetails->execute([':totalAmount' => $totalAmount, ':trnRef' => $payTrnReference, ':accountNo' => 20202020]);
        }else{
            // Delete the shipping payment record
            $stmtDeleteShippingPayments = $conn->prepare("DELETE FROM shippingPayments WHERE sPayId = :payRefId");
            $stmtDeleteShippingPayments->execute([':payRefId' => $payRefID]);

            // Update Transaction Status Text and authorization details to "Deleted" and NULL respectively
            $stmtUpdateTransaction = $conn->prepare("UPDATE transactions SET trnStatus = 1, trnStateText = 'Deleted', trnAuthorizer = :authorizer WHERE trnReference = :trnRef");
            $stmtUpdateTransaction->execute([':authorizer' => $usrID, ':trnRef' => $payTrnReference]);

            // If there are no other items for the account, we will delete the transaction details for the account
            $stmtDeleteTrnDetails = $conn->prepare("DELETE FROM trnDetails WHERE trdReference = :trnRef");
            $stmtDeleteTrnDetails->execute([':trnRef' => $payTrnReference]);
        }

        $narration = generateTrnNarration($shpID, $aAccount);
        $stmtUpdateTrnDetails = $conn->prepare("UPDATE trnDetails SET trdNarration = ? where trdReference = ?");
        $stmtUpdateTrnDetails->execute([$narration, $payTrnReference]);

        $conn->commit();
        echo json_encode([
            "msg" => "success",
            "trnRef" => $payTrnReference
        ]);

        $value->generateUserActivityLog(
            $user,
            "TRPT Delete",
            "$payTrnReference, $itemText"
        );
    } catch (\Throwable $th) {
        $conn->rollBack();
        echo json_encode([
            "msg" => "failed",
            "error" => $th->getMessage(),
            "line" => $th->getLine(),
            "file" => $th->getFile(),
            "trace" => $th->getTrace()
        ]);
    }
}

function generateTrnNarration($shiID, $account){
    global $conn;
    $stmtShipping = $conn->prepare("SELECT shpContainerNo as 'Cont No', shpSequenceNo as 'Sq No' from shippings WHERE shpID = :shpID limit 1");
    $stmtShipping->execute([':shpID' => $shiID]);
    $shipping = $stmtShipping->fetch(PDO::FETCH_ASSOC);

    $shippingText = '';
    $shippingText = implode(', ', array_map(
        fn($key, $value) => "$key: $value",
        array_keys($shipping),
        $shipping
    ));

    $stmtItems = $conn->prepare("SELECT count(si.shiID) as Items, sum(i.itemQty) as Qty 
        from shippingItems si
        join items i on i.itemID = si.shiItem
        join shippingPayments sp on sp.sPayID = si.shiPayReference
        WHERE  shiShippingID = ? AND sp.sPayAccount = ?");
    $stmtItems->execute([$shiID, $account]);
    $items = $stmtItems->fetch(PDO::FETCH_ASSOC);

    $itemText = '';
    $itemText = implode(', ', array_map(
        fn($key, $value) => "$key: $value",
        array_keys($items),
        $items
    ));
    return "$shippingText, $itemText";
}

?>