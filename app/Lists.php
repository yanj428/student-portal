<?php
// Route handlers shared by the admin-editable lists (quick links, community
// service resources and events, archived slides, calendar events). Each takes
// the list's collection name, so the lists keep their own collections.

final class Lists
{
    // GET: the whole list under $key, each item through $publicFn.
    public static function list(string $collection, string $key, callable $publicFn): Closure
    {
        return fn() => Response::json([$key => array_map($publicFn, Db::read($collection))]);
    }

    // PUT .../reorder: `orderedIds` must be exactly the current ids, in the new
    // order. Register it before the "/:id" routes so "reorder" is never read as an id.
    public static function reorder(string $collection, string $key, callable $publicFn, string $noun): Closure
    {
        return function (Request $req) use ($collection, $key, $publicFn, $noun) {
            $orderedIds = $req->input('orderedIds');
            if (!is_array($orderedIds) || !array_is_list($orderedIds) || array_filter($orderedIds, fn($id) => !is_string($id))) {
                return Response::error('orderedIds must be an array of ids.', 400);
            }
            $byId = array_column(Db::read($collection), null, 'id');
            $sameSet = count($orderedIds) === count($byId) && count(array_unique($orderedIds)) === count($orderedIds)
                && !array_diff($orderedIds, array_map('strval', array_keys($byId)));
            if (!$sameSet) return Response::error("orderedIds must match the current $noun exactly.", 400);
            Db::write($collection, array_map(fn($id) => $byId[$id], $orderedIds));
            return Response::json([$key => array_map($publicFn, Db::read($collection))]);
        };
    }

    // DELETE .../:id, with a 404 when nothing has that id. $onRemoved($item)
    // runs afterwards (for example to delete an uploaded file).
    public static function delete(string $collection, string $notFound, ?callable $onRemoved = null): Closure
    {
        return function (Request $req) use ($collection, $notFound, $onRemoved) {
            $items = Db::read($collection);
            $removed = Util::findBy($items, 'id', $req->params['id']);
            if (!$removed) return Response::error($notFound, 404);
            Db::write($collection, array_values(array_filter($items, fn($i) => $i['id'] !== $req->params['id'])));
            if ($onRemoved) $onRemoved($removed);
            return Response::json(['ok' => true]);
        };
    }
}
