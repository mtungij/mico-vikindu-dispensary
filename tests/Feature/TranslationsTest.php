<?php

namespace Tests\Feature;

use Tests\TestCase;

class TranslationsTest extends TestCase
{
    public function test_translations_load_from_the_lang_directory(): void
    {
        // Laravel prefers resources/lang when it exists, which would hide every file in lang/.
        $this->assertDirectoryDoesNotExist(resource_path('lang'));
        $this->assertSame(base_path('lang'), app()->langPath());

        app()->setLocale('sw');
        $this->assertSame('Ongeza Mtumishi', __('staff.add_staff'));
        $this->assertSame('Imepangwa', __('appointments.scheduled'));
        $this->assertSame('Miadi', __('appointments.appointment'));
        $this->assertNotSame('opd_workflow.title', __('opd_workflow.title'));
    }
}
