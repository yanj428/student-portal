<?php
// The week's lunch menu: a picture or a PDF.

const LUNCH_WEEK_LABEL_MAX = 100;

function lunch_week_label(Request $req): string
{
    $label = $req->input('weekLabel');
    return is_string($label) ? trim($label) : '';
}

return function (App $app): void {
    $admin = [Auth::class, 'requireAdmin'];

    $app->post('/api/admin/lunch-image', $admin, function (Request $req) {
        if ($error = Uploads::receive($req, 'image', 10, Uploads::LUNCH, allowPdf: true)) return Response::error($error, 400);
        if (!$req->file) return Response::error('No file was uploaded.', 400);
        $weekLabel = lunch_week_label($req);
        if (Util::len($weekLabel) > LUNCH_WEEK_LABEL_MAX) {
            Uploads::discard($req);
            return Response::error('Week label must be ' . LUNCH_WEEK_LABEL_MAX . ' characters or fewer.', 400);
        }
        $content = Db::readContent();
        $previous = $content['lunchSchedule']['imageUrl'] ?? '';
        $content['lunchSchedule'] = ['weekLabel' => $weekLabel, 'imageUrl' => '/uploads/' . Uploads::LUNCH . '/' . $req->file['filename']];
        Db::writeContent($content);
        Uploads::remove($previous, Uploads::LUNCH);
        return Response::json(['lunchSchedule' => $content['lunchSchedule']], 201);
    });

    // Changes just the week label of the menu that is already published.
    $app->put('/api/admin/lunch-image', $admin, function (Request $req) {
        $weekLabel = lunch_week_label($req);
        if (Util::len($weekLabel) > LUNCH_WEEK_LABEL_MAX) return Response::error('Week label must be ' . LUNCH_WEEK_LABEL_MAX . ' characters or fewer.', 400);
        $content = Db::readContent();
        if (empty($content['lunchSchedule']['imageUrl'])) return Response::error('There is no lunch menu to edit.', 404);
        $content['lunchSchedule'] = [...$content['lunchSchedule'], 'weekLabel' => $weekLabel];
        Db::writeContent($content);
        return Response::json(['lunchSchedule' => $content['lunchSchedule']]);
    });

    $app->delete('/api/admin/lunch-image', $admin, function () {
        $content = Db::readContent();
        $imageUrl = $content['lunchSchedule']['imageUrl'] ?? '';
        $content['lunchSchedule'] = ['weekLabel' => '', 'imageUrl' => ''];
        Db::writeContent($content);
        Uploads::remove($imageUrl, Uploads::LUNCH);
        return Response::json(['lunchSchedule' => $content['lunchSchedule']]);
    });
};
