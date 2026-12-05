<?php
// Meet Your Council: Student Council and General Council members, for the
// high school and the middle school.

function public_member(array $m): array
{
    return [
        'id' => $m['id'],
        'name' => $m['name'],
        'role' => $m['role'],
        'grade' => $m['grade'] ?? '',
        'photoUrl' => $m['photoUrl'] ?? '',
        'group' => ($m['group'] ?? '') === 'general-council' ? 'general-council' : 'student-council',
        'level' => ($m['level'] ?? '') === 'ms' ? 'ms' : 'hs',
        'createdAt' => $m['createdAt'] ?? null,
    ];
}

// The admin panel and the public tree page both group members by school
// level (HS/MS) crossed with council (Student/General); this is the one place
// that combination is worked out, so both match the bucket key the admin
// page sends for reordering.
function council_bucket(array $m): string
{
    $p = public_member($m);
    return "{$p['level']}-{$p['group']}";
}

function read_council_fields(?array $body): array
{
    $body ??= [];
    $name = $body['name'] ?? null;
    $role = $body['role'] ?? null;
    $grade = $body['grade'] ?? null;
    if (!Util::isNonEmptyString($name)) return ['error' => 'Name is required.'];
    if (!Util::isNonEmptyString($role)) return ['error' => 'Position is required.'];
    if (!is_string($grade)) return ['error' => 'Grade must be text (it can be blank).'];
    return ['fields' => [
        'name' => trim($name),
        'role' => trim($role),
        'grade' => trim($grade),
        'group' => ($body['group'] ?? null) === 'general-council' ? 'general-council' : 'student-council',
        'level' => ($body['level'] ?? null) === 'ms' ? 'ms' : 'hs',
    ]];
}

return function (App $app): void {
    $admin = [Auth::class, 'requireAdmin'];
    $list = Lists::list('council', 'council', 'public_member');
    $app->get('/api/council', [Auth::class, 'requireActiveStudent'], $list);
    $app->get('/api/admin/council', $admin, $list);

    $app->post('/api/admin/council', $admin, function (Request $req) {
        if ($error = Uploads::receive($req, 'photo', 4, Uploads::COUNCIL_PHOTOS)) return Response::error($error, 400);
        $read = read_council_fields($req->body);
        if (isset($read['error'])) {
            Uploads::discard($req);
            return Response::error($read['error'], 400);
        }
        $item = [
            'id' => Util::uuid(),
            ...$read['fields'],
            'photoUrl' => $req->file ? '/uploads/' . Uploads::COUNCIL_PHOTOS . '/' . $req->file['filename'] : '',
            'createdAt' => Util::nowIso(),
        ];
        Db::write('council', [...Db::read('council'), $item]);
        return Response::json(['member' => public_member($item)], 201);
    });

    // Registered before /:id so "reorder" can never be mistaken for a member id.
    // Reorders one council (bucket) and leaves everyone else where they are.
    $app->put('/api/admin/council/reorder', $admin, function (Request $req) {
        $bucket = $req->input('bucket');
        $orderedIds = $req->input('orderedIds');
        if (!is_string($bucket) || $bucket === '') return Response::error('bucket is required.', 400);
        if (!is_array($orderedIds) || !array_is_list($orderedIds) || array_filter($orderedIds, fn($id) => !is_string($id))) {
            return Response::error('orderedIds must be an array of ids.', 400);
        }
        $items = Db::read('council');
        $byId = array_column(array_filter($items, fn($m) => council_bucket($m) === $bucket), null, 'id');
        $sameSet = count($orderedIds) === count($byId) && count(array_unique($orderedIds)) === count($orderedIds)
            && !array_diff($orderedIds, array_map('strval', array_keys($byId)));
        if (!$sameSet) return Response::error('orderedIds must match the current members of that council exactly.', 400);

        $cursor = 0;
        $next = array_map(fn($m) => council_bucket($m) === $bucket ? $byId[$orderedIds[$cursor++]] : $m, $items);
        Db::write('council', $next);
        return Response::json(['council' => array_map('public_member', $next)]);
    });

    $app->put('/api/admin/council/:id', $admin, function (Request $req) {
        if ($error = Uploads::receive($req, 'photo', 4, Uploads::COUNCIL_PHOTOS)) return Response::error($error, 400);
        $read = read_council_fields($req->body);
        if (isset($read['error'])) {
            Uploads::discard($req);
            return Response::error($read['error'], 400);
        }
        $items = Db::read('council');
        foreach ($items as &$item) {
            if ($item['id'] !== $req->params['id']) continue;
            $previousPhotoUrl = $item['photoUrl'] ?? '';
            $item = [...$item, ...$read['fields']];
            if ($req->file) $item['photoUrl'] = '/uploads/' . Uploads::COUNCIL_PHOTOS . '/' . $req->file['filename'];
            elseif ($req->input('removePhoto') === 'true') $item['photoUrl'] = '';
            Db::write('council', $items);
            if (($item['photoUrl'] ?? '') !== $previousPhotoUrl) Uploads::remove($previousPhotoUrl, Uploads::COUNCIL_PHOTOS);
            return Response::json(['member' => public_member($item)]);
        }
        Uploads::discard($req);
        return Response::error('Council member not found.', 404);
    });

    $app->delete('/api/admin/council/:id', $admin, Lists::delete('council', 'Council member not found.', fn($m) => Uploads::remove($m['photoUrl'] ?? '', Uploads::COUNCIL_PHOTOS)));
};
