<?php

namespace Tests\Feature\Admin;

use Exception;
use PHPUnit\Framework\Attributes\DataProvider;

abstract class BaseAdminResourceTestCase extends BaseAdminTestCase
{
    protected static ?string $resourceClass = null;

    /**
     * Restrict the pages rendered by test_page_renders to these page names (null = all pages).
     * Pages already mounted by more specific tests can be left out.
     *
     * @var string[]|null
     */
    protected static ?array $renderPages = null;

    #[DataProvider('providerPageRenderData')]
    public function test_page_renders(string $name, $dataGenerator)
    {
        $this->actingAsSuperUser();
        $parameters = $dataGenerator();

        $this->get(static::$resourceClass::getUrl($name, $parameters))->assertSuccessful();
    }

    public static function providerPageRenderData()
    {
        if (! static::$resourceClass) {
            throw new Exception('You must specify the resource class to use the BaseAdminResourceTestCase');
        }

        $pages = static::$resourceClass::getPages();

        if (static::$renderPages !== null) {
            $pages = array_intersect_key($pages, array_flip(static::$renderPages));
        }

        return collect($pages)->mapWithKeys(function ($page, $name) {
            return [$name => [$name, fn () => (in_array($name, ['index', 'create']) ? [] : ['record' => self::makeFactoryModel()->create()])]];
        })->all();
    }

    protected static function makeFactoryModel(): \Illuminate\Database\Eloquent\Factories\Factory|\Illuminate\Database\Eloquent\FactoryBuilder
    {
        $model = static::$resourceClass::getModel();
        if (method_exists($model, 'factory')) {
            return $model::factory();
        }

        return factory($model);
    }
}
