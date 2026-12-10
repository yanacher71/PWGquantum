<?php
declare(strict_types=1);

function pwg_org_schema(PDO $db): void {
    $suffix = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $db->exec("CREATE TABLE IF NOT EXISTS pwg_organizations (
        id CHAR(32) PRIMARY KEY, name VARCHAR(200) NOT NULL, status VARCHAR(16) NOT NULL,
        contact_name VARCHAR(160) NOT NULL, contact_email VARCHAR(254) NOT NULL,
        billing_address TEXT NOT NULL, shipping_address TEXT NOT NULL,
        currency CHAR(3) NOT NULL, created_at VARCHAR(19) NOT NULL, updated_at VARCHAR(19) NOT NULL
    )" . $suffix);
    $db->exec("CREATE TABLE IF NOT EXISTS pwg_workspaces (
        id CHAR(32) PRIMARY KEY, organization_id CHAR(32) NOT NULL, name VARCHAR(200) NOT NULL,
        status VARCHAR(16) NOT NULL, created_at VARCHAR(19) NOT NULL,
        FOREIGN KEY (organization_id) REFERENCES pwg_organizations(id)
    )" . $suffix);
    $db->exec("CREATE TABLE IF NOT EXISTS pwg_org_memberships (
        organization_id CHAR(32) NOT NULL, customer_id CHAR(32) NOT NULL, role VARCHAR(24) NOT NULL,
        PRIMARY KEY (organization_id, customer_id),
        FOREIGN KEY (organization_id) REFERENCES pwg_organizations(id),
        FOREIGN KEY (customer_id) REFERENCES pwg_portal_customers(id)
    )" . $suffix);
}
function pwg_org_save(array $ctx): never {
    if (!$ctx['admin']) { http_response_code(403); throw new InvalidArgumentException('Staff sign-in is required.'); }
    $db = $ctx['db'];
    $id = pwg_portal_input('organization_id',32,false);
    $name = pwg_portal_input('organization_name',200);
    $workspace = pwg_portal_input('workspace_name',200);
    $contact = pwg_portal_input('contact_name',160,false);
    $email = pwg_portal_input('contact_email',254,false);
    if ($email !== '' && !filter_var($email,FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid contact email.');
    $billing = pwg_portal_input('billing_address',2000,false);
    $shipping = pwg_portal_input('shipping_address',2000,false);
    $currency = pwg_portal_input('currency',3);
    if (!in_array($currency,['USD','EUR','GBP'],true)) throw new InvalidArgumentException('Invalid currency.');
    $now = pwg_portal_now();
    $db->beginTransaction();
    try {
        if ($id === '') {
            $id = pwg_portal_id();
            pwg_portal_query($db,"INSERT INTO pwg_organizations (id,name,status,contact_name,contact_email,billing_address,shipping_address,currency,created_at,updated_at) VALUES (?,?,'draft',?,?,?,?,?,?,?)",[$id,$name,$contact,$email,$billing,$shipping,$currency,$now,$now]);
            pwg_portal_query($db,"INSERT INTO pwg_workspaces (id,organization_id,name,status,created_at) VALUES (?,?,?,'draft',?)",[pwg_portal_id(),$id,$workspace,$now]);
        } else {
            if (!pwg_portal_one($db,"SELECT id FROM pwg_organizations WHERE id=? AND status='draft'",[$id])) throw new InvalidArgumentException('Draft not found.');
            pwg_portal_query($db,"UPDATE pwg_organizations SET name=?,contact_name=?,contact_email=?,billing_address=?,shipping_address=?,currency=?,updated_at=? WHERE id=? AND status='draft'",[$name,$contact,$email,$billing,$shipping,$currency,$now,$id]);
            pwg_portal_query($db,"UPDATE pwg_workspaces SET name=? WHERE organization_id=? AND status='draft'",[$workspace,$id]);
        }
        pwg_portal_audit($db,$ctx,'organization.draft_saved',$id);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    pwg_portal_flash('Draft workspace saved. No customer access has been granted.');
    pwg_portal_redirect('admin-organizations',['id'=>$id]);
}
