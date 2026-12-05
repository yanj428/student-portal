<?php
// The school year calendar picture shown on the School Calendar page.

const CALENDAR_LABEL_MAX = 100;

return function (App $app): void {
    $admin = [Auth::class, 'requireAdmin'];

    $app->post('/api/admin/calendar-image', $admin, function (Request $req) {
        if ($error = Uploads::receive($req, 'image', 10, Uploads::CALENDAR)) return Response::error($error, 400);
        if (!$req->file) return Response::error('No image was uploaded.', 400);
        $label = $req->input('label');
        $label = is_string($label) ? trim($label) : '';
        if (Util::len($label) > CALENDAR_LABEL_MAX) {
            Uploads::discard($req);
            return Response::error('Label must be ' . CALENDAR_LABEL_MAX . ' characters or fewer.', 400);
        }
        $content = Db::readContent();
        $previous = $content['calendarImage']['imageUrl'] ?? '';
        $content['calendarImage'] = ['label' => $label, 'imageUrl' => '/uploads/' . Uploads::CALENDAR . '/' . $req->file['filename']];
        Db::writeContent($content);
        Uploads::remove($previous, Uploads::CALENDAR);
        return Response::json(['calendarImage' => $content['calendarImage']], 201);
    });

    $app->delete('/api/admin/calendar-image', $admin, function () {
        $content = Db::readContent();
        $imageUrl = $content['calendarImage']['imageUrl'] ?? '';
        $content['calendarImage'] = ['label' => '', 'imageUrl' => ''];
        Db::writeContent($content);
        Uploads::remove($imageUrl, Uploads::CALENDAR);
        return Response::json(['calendarImage' => $content['calendarImage']]);
    });
};
