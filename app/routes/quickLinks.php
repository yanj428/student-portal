<?php
// Quick Links: the school sites students use most, each with an optional logo.

function public_link(array $q): array
{
    return ['id' => $q['id'], 'label' => $q['label'], 'url' => $q['url'], 'logoUrl' => $q['logoUrl'] ?? '', 'createdAt' => $q['createdAt'] ?? null];
}

function quick_link_error(Request $req): ?string
{
    $label = $req->input('label');
    $url = $req->input('url');
    if (!Util::isNonEmptyString($label)) return 'Label is required.';
    if (!Util::isNonEmptyString($url)) return 'URL is required.';
    return Url::validateOptional($url, 'URL', allowHttp: true);
}

return function (App $app): void {
    $admin = [Auth::class, 'requireAdmin'];
    $list = Lists::list('quickLinks', 'quickLinks', 'public_link');
    $app->get('/api/quick-links', [Auth::class, 'requireActiveStudent'], $list);
    $app->get('/api/admin/quick-links', $admin, $list);

    $app->post('/api/admin/quick-links', $admin, function (Request $req) {
        if ($error = Uploads::receive($req, 'logo', 4, Uploads::QUICK_LINK_LOGOS)) return Response::error($error, 400);
        if ($error = quick_link_error($req)) {
            Uploads::discard($req);
            return Response::error($error, 400);
        }
        $item = [
            'id' => Util::uuid(),
            'label' => trim($req->input('label')),
            'url' => Url::normalize($req->input('url')),
            'logoUrl' => $req->file ? '/uploads/' . Uploads::QUICK_LINK_LOGOS . '/' . $req->file['filename'] : '',
            'createdAt' => Util::nowIso(),
        ];
        Db::write('quickLinks', [...Db::read('quickLinks'), $item]);
        return Response::json(['quickLink' => public_link($item)], 201);
    });

    // Registered before /:id so "reorder" can never be mistaken for an id
    // (the council reorder route needed the same fix first).
    $app->put('/api/admin/quick-links/reorder', $admin, Lists::reorder('quickLinks', 'quickLinks', 'public_link', 'quick links'));

    $app->put('/api/admin/quick-links/:id', $admin, function (Request $req) {
        if ($error = Uploads::receive($req, 'logo', 4, Uploads::QUICK_LINK_LOGOS)) return Response::error($error, 400);
        if ($error = quick_link_error($req)) {
            Uploads::discard($req);
            return Response::error($error, 400);
        }
        $items = Db::read('quickLinks');
        foreach ($items as &$item) {
            if ($item['id'] !== $req->params['id']) continue;
            $previousLogoUrl = $item['logoUrl'] ?? '';
            $item['label'] = trim($req->input('label'));
            $item['url'] = Url::normalize($req->input('url'));
            if ($req->file) $item['logoUrl'] = '/uploads/' . Uploads::QUICK_LINK_LOGOS . '/' . $req->file['filename'];
            elseif ($req->input('removeLogo') === 'true') $item['logoUrl'] = '';
            Db::write('quickLinks', $items);
            if (($item['logoUrl'] ?? '') !== $previousLogoUrl) Uploads::remove($previousLogoUrl, Uploads::QUICK_LINK_LOGOS);
            return Response::json(['quickLink' => public_link($item)]);
        }
        Uploads::discard($req);
        return Response::error('Quick link not found.', 404);
    });

    $app->delete('/api/admin/quick-links/:id', $admin, Lists::delete('quickLinks', 'Quick link not found.', fn($q) => Uploads::remove($q['logoUrl'] ?? '', Uploads::QUICK_LINK_LOGOS)));
};
