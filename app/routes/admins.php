<?php
// Admin account management (owner only): listing, changing a role and
// removing admins. New admin accounts are deliberately not creatable through
// the site: the first admin is made at startup from the ADMIN_PASSWORD setting.

return function (App $app): void {
    $owner = [Auth::class, 'requireOwnerAdmin'];

    $app->get('/api/admin/admins', $owner, fn() => Response::json(['admins' => Db::listAdmins()]));

    $app->patch('/api/admin/admins/:id/role', $owner, function (Request $req) {
        $role = $req->input('role');
        if ($role !== 'owner' && $role !== 'editor') return Response::error('Role must be "owner" or "editor".', 400);
        $admin = Db::findAdminById($req->params['id']);
        if (!$admin) return Response::error('Admin not found.', 404);
        if ($admin['role'] === 'owner' && $role === 'editor' && Db::ownerCount() <= 1) {
            return Response::error('At least one owner admin must remain.', 400);
        }
        Db::updateAdminRole($admin['id'], $role);
        Db::logAuditEvent(Auth::adminUsername(), 'admin.role_change', ['username' => $admin['username'], 'role' => $role]);
        return Response::json(['ok' => true]);
    });

    $app->delete('/api/admin/admins/:id', $owner, function (Request $req) {
        if ($req->params['id'] === Session::get('adminId')) {
            return Response::error("You can't remove your own admin account while logged in as it.", 400);
        }
        if (Db::adminCount() <= 1) return Response::error('At least one admin account must remain.', 400);
        $admin = Db::findAdminById($req->params['id']);
        if (!$admin) return Response::error('Admin not found.', 404);
        if ($admin['role'] === 'owner' && Db::ownerCount() <= 1) return Response::error('At least one owner admin must remain.', 400);
        Db::deleteAdmin($admin['id']);
        // Ends the deleted admin's sign-ins now, rather than at their next request.
        Db::destroyAdminSessions($admin['id']);
        Db::logAuditEvent(Auth::adminUsername(), 'admin.delete', ['deletedUsername' => $admin['username']]);
        return Response::json(['ok' => true]);
    });
};
