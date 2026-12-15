<?php

/**
 * @package ThemePlate
 */

namespace Tests;

use ReflectionProperty;

/**
 * Makes the loaded core plugin report another version, as an installed core of that version would.
 */
trait ReportsCoreVersion
{
    private ?string $loadedCoreVersion = null;

    protected function useCoreVersion(string $version): void
    {
        $core = cardanoPress();
        $data = new ReflectionProperty($core, 'data');
        $values = $data->getValue($core);

        $this->loadedCoreVersion ??= $values['Version'];

        $data->setValue($core, array_merge($values, ['Version' => $version]));
    }

    protected function restoreCoreVersion(): void
    {
        if (null === $this->loadedCoreVersion) {
            return;
        }

        $this->useCoreVersion($this->loadedCoreVersion);

        $this->loadedCoreVersion = null;
    }
}
