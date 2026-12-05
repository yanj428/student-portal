<?php
// The links shown under "Resources" on the Community Service page.

const CS_RESOURCE_TITLE_MAX = 150;

function public_resource(array $r): array
{
    return ['id' => $r['id'], 'title' => $r['title'], 'url' => $r['url'], 'createdAt' => $r['createdAt']];
}

function cs_resource_error(Request $req): ?string
{
    $title = $req->input('title');
    $url = $req->input('url');
    if (!Util::isNonEmptyString($title)) return 'Title is required.';
    if (Util::len(trim($title)) > CS_RESOURCE_TITLE_MAX) return 'Title must be ' . CS_RESOURCE_TITLE_MAX . ' characters or fewer.';
    if (!Util::isNonEmptyString($url)) return 'Link is required.';
    return Url::validateOptional($url, 'Link', allowHttp: true);
}

return function (App $app): void {
    $admin = [Auth::class, 'requireAdmin'];
    $list = Lists::list('csResources', 'resources', 'public_resource');
    $app->get('/api/cs-resources', [Auth::class, 'requireActiveStudent'], $list);
    $app->get('/api/admin/cs-resources', $admin, $list);

    $app->post('/api/admin/cs-resources', $admin, function (Request $req) {
        if ($error = cs_resource_error($req)) return Response::error($error, 400);
        $item = ['id' => Util::uuid(), 'title' => trim($req->input('title')), 'url' => Url::normalize($req->input('url')), 'createdAt' => Util::nowIso()];
        Db::write('csResources', [...Db::read('csResources'), $item]);
        return Response::json(['resource' => public_resource($item)], 201);
    });

    // Registered before /:id so "reorder" can never be mistaken for a resource id.
    $app->put('/api/admin/cs-resources/reorder', $admin, Lists::reorder('csResources', 'resources', 'public_resource', 'resources'));

    $app->put('/api/admin/cs-resources/:id', $admin, function (Request $req) {
        if ($error = cs_resource_error($req)) return Response::error($error, 400);
        $items = Db::read('csResources');
        foreach ($items as &$item) {
            if ($item['id'] !== $req->params['id']) continue;
            $item['title'] = trim($req->input('title'));
            $item['url'] = Url::normalize($req->input('url'));
            Db::write('csResources', $items);
            return Response::json(['resource' => public_resource($item)]);
        }
        return Response::error('Resource not found.', 404);
    });

    $app->delete('/api/admin/cs-resources/:id', $admin, Lists::delete('csResources', 'Resource not found.'));
};
