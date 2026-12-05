<?php
// Page content: the weekly slide, the lunch schedule image and the school
// year calendar image.

const CONTENT_LABEL_MAX = 100;

// Images are set by the upload endpoints, which give a /uploads/... path.
// Outside addresses aren't accepted: the CSP only allows our own images, so
// they would show broken. ".." is refused so the value can't point outside
// the uploads folder.
function is_valid_image_value(mixed $value): bool
{
    if ($value === '') return true;
    if (!is_string($value)) return false;
    return str_starts_with($value, '/uploads/') && !str_contains($value, '..') && !str_contains($value, '\\');
}

// A JSON object (not a list, a string or null).
function is_json_object(mixed $value): bool
{
    return is_array($value) && ($value === [] || !array_is_list($value));
}

function validate_content(mixed $content): array
{
    if (!is_array($content)) return ['error' => 'Invalid content.'];
    foreach (array_keys(Db::DEFAULT_CONTENT) as $key) {
        if (!is_json_object($content[$key] ?? null)) return ['error' => "\"$key\" is invalid."];
    }

    $slide = $content['weeklySlide'];
    $slideWeekLabel = $slide['weekLabel'] ?? null;
    $canvaEmbedUrl = $slide['canvaEmbedUrl'] ?? null;
    $pastedEmbed = $slide['embedUrl'] ?? '';
    if (!is_string($slideWeekLabel) || !is_string($canvaEmbedUrl) || !is_string($pastedEmbed)) {
        return ['error' => 'Weekly slide needs a week label and a Canva link or embed (all can be blank).'];
    }
    if (Util::len($slideWeekLabel) > CONTENT_LABEL_MAX) return ['error' => 'Week label must be ' . CONTENT_LABEL_MAX . ' characters or fewer.'];
    if ($error = Url::validateOptional($canvaEmbedUrl, 'Canva link', ['canva.com', 'canva.link'])) return ['error' => $error];
    // The slide is either a normal link (opened in a new tab) or an embed
    // (shown on the page), never both.
    $embed = Canva::extractEmbed($pastedEmbed);
    if (isset($embed['error'])) return ['error' => $embed['error']];
    if (trim($canvaEmbedUrl) !== '' && $embed['url'] !== '') return ['error' => 'Use either a Canva link or an embed, not both. Clear one of them.'];

    $lunch = $content['lunchSchedule'];
    $lunchWeekLabel = $lunch['weekLabel'] ?? null;
    $imageUrl = $lunch['imageUrl'] ?? null;
    if (!is_string($lunchWeekLabel) || !is_string($imageUrl)) return ['error' => 'Lunch schedule needs a week label and image (both can be blank).'];
    if (Util::len($lunchWeekLabel) > CONTENT_LABEL_MAX) return ['error' => 'Week label must be ' . CONTENT_LABEL_MAX . ' characters or fewer.'];
    if (!is_valid_image_value($imageUrl)) return ['error' => 'Lunch schedule image must be an uploaded image.'];

    $calendar = $content['calendarImage'];
    $calendarLabel = $calendar['label'] ?? null;
    $calendarImageUrl = $calendar['imageUrl'] ?? null;
    if (!is_string($calendarLabel) || !is_string($calendarImageUrl)) return ['error' => 'Calendar image needs a label and image (both can be blank).'];
    if (Util::len($calendarLabel) > CONTENT_LABEL_MAX) return ['error' => 'Calendar label must be ' . CONTENT_LABEL_MAX . ' characters or fewer.'];
    if (!is_valid_image_value($calendarImageUrl)) return ['error' => 'Calendar image must be an uploaded image.'];

    // Rebuilt from only the fields above rather than passed through as-is: an
    // admin is trusted to manage this content, not to store arbitrary extra fields.
    return ['fields' => [
        'weeklySlide' => ['weekLabel' => trim($slideWeekLabel), 'canvaEmbedUrl' => Url::normalize($canvaEmbedUrl), 'embedUrl' => $embed['url']],
        'lunchSchedule' => ['weekLabel' => trim($lunchWeekLabel), 'imageUrl' => $imageUrl],
        'calendarImage' => ['label' => trim($calendarLabel), 'imageUrl' => $calendarImageUrl],
    ]];
}

return function (App $app): void {
    $app->get('/api/content', [Auth::class, 'requireActiveStudent'], fn() => Response::json(['content' => Db::readContent()]));
    $app->get('/api/admin/content', [Auth::class, 'requireAdmin'], fn() => Response::json(['content' => Db::readContent()]));

    $app->put('/api/admin/content', [Auth::class, 'requireAdmin'], function (Request $req) {
        $result = validate_content($req->input('content'));
        if (isset($result['error'])) return Response::error($result['error'], 400);
        Db::writeContent($result['fields']);
        return Response::json(['content' => $result['fields']]);
    });
};
