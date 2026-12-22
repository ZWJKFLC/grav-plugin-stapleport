<?php
namespace Grav\Plugin;

use Grav\Common\Plugin;
use Stapleport\Tips\Tips;

require_once __DIR__.'/src/Tips.php';

class StapleportPlugin extends Plugin
{
    public static function getSubscribedEvents(): array
    {
        return ['onPluginsInitialized'=>['start',0], 'onOutputGenerated'=>['render',0]];
    }

    public function start(): void
    {
        if (!$this->isAdmin()) {
            Tips::route($this->config());
        }
    }

    public function render(): void
    {
        if (!$this->isAdmin()) {
            $this->grav->output = str_replace('<p>[stapleport]</p>', Tips::button($this->config()), $this->grav->output);
        }
    }
}
