<?php

$chat = erLhcoreClassChat::getSession()->load( 'erLhcoreClassModelChat', $Params['user_parameters']['chat_id']);

if ( erLhcoreClassChat::hasAccessToRead($chat) && $currentUser->hasAccessTo('lhfile','use_operator') === true )
{
    $errors = array();
    erLhcoreClassChatEventDispatcher::getInstance()->dispatch('file.before_admin_uploadfile.file_store', array('errors' => & $errors));

    if (empty($errors)) {
        $fileData = erLhcoreClassModelChatConfig::fetch('file_configuration');
        $data = (array)$fileData->data;

        // The custom portal supports images up to 20 MiB, independently of native LHC limits.
        // Never apply the override to other chats or unverified requests.
        if (($_SERVER['HTTP_X_VIPV_UPLOAD'] ?? '') === '1') {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (int)$currentUser->getUserID() !== 1 ||
                !is_string($_SERVER['HTTP_X_CSRFTOKEN'] ?? null) ||
                !$currentUser->validateCSFRToken($_SERVER['HTTP_X_CSRFTOKEN']) ||
                !erLhcoreClassChat::hasAccessToWrite($chat)) {
                http_response_code(403);echo json_encode(['error'=>'true','error_msg'=>'Доступ запрещён']);exit;
            }
            require_once __DIR__.'/../../lib/vipv/accounts.php';
            $q=portalDb()->prepare('SELECT 1 FROM vipv_portal_chats WHERE chat_id=?');
            $q->execute([(int)$chat->id]);
            if (!$q->fetchColumn()) {http_response_code(403);echo json_encode(['error'=>'true','error_msg'=>'Не клиентский диалог']);exit;}
            $f=$_FILES['files']??[];
            $tmp=$f['tmp_name'][0]??null;
            $info=is_string($tmp)&&is_uploaded_file($tmp)?@getimagesize($tmp):false;
            if (!is_array($f['tmp_name']??null)||count($f['tmp_name'])!==1||!$info||
                !in_array($info[2],[IMAGETYPE_PNG,IMAGETYPE_JPEG],true)||
                $info[0]*$info[1]>40000000||max($info[0],$info[1])>12000||
                ($f['error'][0]??-1)!==UPLOAD_ERR_OK||($f['size'][0]??0)>20*1024*1024) {
                http_response_code(400);echo json_encode(['error'=>'true','error_msg'=>'Разрешены PNG/JPEG до 20 МБ']);exit;
            }
            $data['fs_max']=20480;
            $data['ft_op']='png|jpe?g';
            $data['remove_meta']=true;
        }

        $userData = $currentUser->getUserData();

        $path = 'var/storage/' . date('Y') . 'y/' . date('m') . '/' . date('d') . '/' . $chat->id . '/';

        erLhcoreClassChatEventDispatcher::getInstance()->dispatch('file.uploadfileadmin.file_path', array('path' => & $path, 'storage_id' => $chat->id));

        $upload_handler = new erLhcoreClassFileUpload(array(
            'check_suspicious_pdf' => (isset($data['check_suspicious_pdf']) ? $data['check_suspicious_pdf'] : false),
            'remove_meta' => (isset($data['remove_meta']) ? $data['remove_meta'] : false),
            'name_support' => $userData->name_support,
            'user_id' => $currentUser->getUserID(),
            'max_file_size' => $data['fs_max'] * 1024,
            'accept_file_types_lhc' => '/\.(' . $data['ft_op'] . ')$/i',
            'chat' => $chat,
            'download_via_php' => true,
            'upload_dir' => $path));

        $msg = '';

        if ($upload_handler->uploadedFile instanceof erLhcoreClassModelChatFile) {
            erLhcoreClassChatEventDispatcher::getInstance()->dispatch('file.uploadfileadmin.file_store', array('chat'=> $chat, 'chat_file' => $upload_handler->uploadedFile));
            $msg = '[file=' . $upload_handler->uploadedFile->id . '_' . $upload_handler->uploadedFile->security_hash . (in_array($upload_handler->uploadedFile->extension,['jfif','jpg','jpeg','png']) ? '_img' : '') . ']';
        } elseif (is_object($upload_handler->uploadedFile)) {
            echo json_encode(array('error' => 'true', 'error_msg' => $upload_handler->uploadedFile->error ));
            exit;
        }

        echo json_encode(array('error' => 'false','msg' => $msg));
    } else {
        echo json_encode(array('error' => 'true', 'error_msg' => implode(PHP_EOL, $errors)));
    }
}

exit;

?>