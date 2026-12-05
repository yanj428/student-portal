<?php
// Each student's own home page layout: which sections show, in what order,
// and the content options of each.

return function (App $app): void {
    $student = [Auth::class, 'requireActiveStudent'];

    $app->get('/api/home-layout', $student, fn(Request $req) => Response::json([
        'widgets' => HomeLayout::WIDGETS,
        'jumpTiles' => HomeLayout::JUMP_TILES,
        'heroButtons' => HomeLayout::heroButtons(),
        'heroButtonMax' => HomeLayout::HERO_BUTTON_MAX,
        'layout' => HomeLayout::resolve(Db::getHomeLayout($req->student['id'])),
    ]));

    $app->put('/api/home-layout', $student, function (Request $req) {
        $result = HomeLayout::validateInput($req->body, Db::getHomeLayout($req->student['id']), $req->isJsonObject('settings'));
        if (isset($result['error'])) return Response::error($result['error'], 400);
        Db::setHomeLayout($req->student['id'], $result['layout']);
        return Response::json(['layout' => HomeLayout::resolve($result['layout'])]);
    });

    // Draws one section with options that are not saved yet, so edit mode can
    // show the student what they are about to get. Nothing is stored.
    $app->post('/api/home-layout/preview', $student, function (Request $req) {
        $widget = $req->input('widget');
        $result = HomeLayout::validateWidgetSettings($widget, $req->input('settings'), Db::getHomeLayout($req->student['id'])['settings'] ?? null);
        if (isset($result['error'])) return Response::error($result['error'], 400);
        $html = View::render("partials/home-widgets/$widget", [
            'options' => $result['settings'],
            'student' => Auth::publicStudent($req->student),
            'logsHours' => CsHours::logsServiceHours($req->student['grade']),
        ]);
        return Response::json(['html' => $html, 'settings' => $result['settings']]);
    });

    // Back to the standard layout.
    $app->delete('/api/home-layout', $student, function (Request $req) {
        Db::clearHomeLayout($req->student['id']);
        return Response::json(['layout' => HomeLayout::resolve(null)]);
    });
};
