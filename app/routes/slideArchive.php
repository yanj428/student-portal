<?php
// Past weekly slides. Kept in the order the admin arranged them (new slides
// go to the top), and students see the same order.

function public_slide(array $slide): array
{
    return ['id' => $slide['id'], 'weekLabel' => $slide['weekLabel'], 'canvaEmbedUrl' => $slide['canvaEmbedUrl'], 'archivedAt' => $slide['archivedAt']];
}

function read_slide_fields(Request $req): array
{
    $weekLabel = $req->input('weekLabel');
    $canvaEmbedUrl = $req->input('canvaEmbedUrl');
    if (!Util::isNonEmptyString($weekLabel)) return ['error' => 'Week label is required.'];
    if (!Util::isNonEmptyString($canvaEmbedUrl)) return ['error' => 'Canva link is required.'];
    if ($error = Url::validateOptional($canvaEmbedUrl, 'Canva link', ['canva.com', 'canva.link'])) return ['error' => $error];
    return ['weekLabel' => trim($weekLabel), 'canvaEmbedUrl' => Url::normalize($canvaEmbedUrl)];
}

return function (App $app): void {
    $admin = [Auth::class, 'requireAdmin'];
    $list = Lists::list('slideArchive', 'slides', 'public_slide');
    $app->get('/api/slide-archive', [Auth::class, 'requireActiveStudent'], $list);
    $app->get('/api/admin/slide-archive', $admin, $list);

    // Registered before /:id so "reorder" can never be mistaken for a slide id.
    $app->put('/api/admin/slide-archive/reorder', $admin, Lists::reorder('slideArchive', 'slides', 'public_slide', 'archived slides'));

    // Changes an archived slide's label or link; its place and archive date stay.
    $app->put('/api/admin/slide-archive/:id', $admin, function (Request $req) {
        $fields = read_slide_fields($req);
        if (isset($fields['error'])) return Response::error($fields['error'], 400);
        $slides = Db::read('slideArchive');
        foreach ($slides as &$slide) {
            if ($slide['id'] !== $req->params['id']) continue;
            $slide = [...$slide, ...$fields];
            Db::write('slideArchive', $slides);
            return Response::json(['slide' => public_slide($slide)]);
        }
        return Response::error('Slide not found.', 404);
    });

    $app->post('/api/admin/slide-archive', $admin, function (Request $req) {
        $fields = read_slide_fields($req);
        if (isset($fields['error'])) return Response::error($fields['error'], 400);
        $slide = ['id' => Util::uuid(), ...$fields, 'archivedAt' => Util::nowIso()];
        Db::write('slideArchive', [$slide, ...Db::read('slideArchive')]);
        return Response::json(['slide' => public_slide($slide)], 201);
    });

    $app->delete('/api/admin/slide-archive/:id', $admin, Lists::delete('slideArchive', 'Slide not found.'));
};
