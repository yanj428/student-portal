<?php
// The 17 UN Sustainable Development Goals: clubs show the ones they work on,
// and students tag their community service projects with them.

final class Sdgs
{
    public const NAMES = [
        'No Poverty', 'Zero Hunger', 'Good Health and Well-being', 'Quality Education', 'Gender Equality',
        'Clean Water and Sanitation', 'Affordable and Clean Energy', 'Decent Work and Economic Growth',
        'Industry, Innovation and Infrastructure', 'Reduced Inequalities', 'Sustainable Cities and Communities',
        'Responsible Consumption and Production', 'Climate Action', 'Life Below Water', 'Life on Land',
        'Peace, Justice and Strong Institutions', 'Partnerships for the Goals',
    ];
    // The official picture (png, webp, jpg) wins over a plain colored tile
    // (svg) for the same goal.
    private const EXTENSIONS = ['png', 'webp', 'jpg', 'svg'];

    // The badge image for goal <n> is whichever of public/assets/sdg/<n>.<ext>
    // exists. A goal with no image yet gets no badge, so a card never shows a
    // broken picture.
    public static function badges(array $numbers): array
    {
        $badges = [];
        foreach ($numbers as $number) {
            foreach (self::EXTENSIONS as $ext) {
                if (is_file(Config::$rootDir . "/public/assets/sdg/$number.$ext")) {
                    $badges[] = ['number' => $number, 'url' => "assets/sdg/$number.$ext"];
                    break;
                }
            }
        }
        return $badges;
    }

    // All 17 goals with their badge, for the pickers.
    public static function all(): array
    {
        $goals = [];
        foreach (self::NAMES as $i => $name) {
            $goals[] = ['number' => $i + 1, 'name' => $name, 'url' => self::badges([$i + 1])[0]['url'] ?? ''];
        }
        return $goals;
    }
}
