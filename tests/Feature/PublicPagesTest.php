<?php

namespace Tests\Feature;

/**
 * Public-facing responses: the branded web 404, the GET /api landing page,
 * and JSON errors for everything else under /api.
 */
class PublicPagesTest extends ApiTestCase
{
    public function test_root_is_the_branded_404_page(): void
    {
        $this->get('/')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee('Page Not Found')
            ->assertSee('Go Back')
            ->assertDontSee('Laravel');
    }

    public function test_unknown_web_url_is_the_branded_404_page(): void
    {
        $this->get('/random-invalid-page')
            ->assertNotFound()
            ->assertSee('Page Not Found');
    }

    public function test_api_root_is_an_html_landing_page_for_browsers(): void
    {
        $this->get('/api', ['Accept' => 'text/html'])
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee('Inventaire API')
            ->assertSee('Backend API is running.')
            ->assertSee(url('/api'))
            ->assertDontSee('APP_KEY')
            ->assertDontSee('X-API-KEY');
    }

    public function test_api_root_answers_json_when_asked(): void
    {
        $this->getJson('/api')
            ->assertOk()
            ->assertExactJson([
                'name'     => 'Inventaire API',
                'service'  => 'api',
                'status'   => 'online',
                'message'  => 'Backend API is running.',
                'base_url' => url('/api'),
            ]);
    }

    public function test_unknown_api_endpoint_is_json_404_even_for_browsers(): void
    {
        $this->get('/api/random-invalid-endpoint', ['Accept' => 'text/html'])
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json');

        $this->withHeaders(['X-API-KEY' => self::KEY])
            ->get('/api/random-invalid-endpoint')
            ->assertNotFound()
            ->assertJsonStructure(['message']);
    }

    public function test_api_without_key_is_still_json_401(): void
    {
        $this->get('/api/products')
            ->assertUnauthorized()
            ->assertJson(['code' => 'missing_api_key']);
    }

    public function test_api_without_token_is_still_json_401(): void
    {
        $this->as = null;
        $this->api('GET', '/api/products')->assertUnauthorized();
    }

    public function test_wrong_method_on_api_is_json_405(): void
    {
        $this->delete('/api/test')
            ->assertStatus(405)
            ->assertHeader('Content-Type', 'application/json');
    }

    public function test_existing_health_endpoint_still_works(): void
    {
        $this->withHeaders(['X-API-KEY' => self::KEY])
            ->get('/api/test')
            ->assertOk()
            ->assertExactJson(['message' => 'API is working!']);
    }
}
