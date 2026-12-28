<?php

namespace App\View\Components;

use App\Models\Account;
use App\Models\User;
use App\Services\Workspace\ConsoleNavigation;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\Component;
use Illuminate\View\View;

class AppLayout extends Component
{
    public User $user;

    public ?Account $workspace;

    public ?string $brandColor;

    public string $brandContrast;

    /** @var list<array{label: ?string, items: list<array<string, mixed>>}> */
    public array $navigation;

    public function __construct(ConsoleNavigation $navigation)
    {
        $this->user = Auth::user();
        $this->workspace = $this->user->account;
        $this->brandColor = $this->workspace?->brandColor();
        $this->brandContrast = $this->contrastFor($this->brandColor);
        $this->navigation = $navigation->groups($this->user);
    }

    /**
     * Get the view / contents that represents the component.
     */
    public function render(): View
    {
        return view('layouts.app');
    }

    private function contrastFor(?string $color): string
    {
        if ($color === null) {
            return '#ffffff';
        }

        [$red, $green, $blue] = array_map(function (string $hex): float {
            $channel = hexdec($hex) / 255;

            return $channel <= 0.03928 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($color, 1), 2));
        $luminance = 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;

        $onWhite = 1.05 / ($luminance + 0.05);
        $onDark = ($luminance + 0.05) / 0.059;

        return $onDark > $onWhite ? '#0f172a' : '#ffffff';
    }
}
