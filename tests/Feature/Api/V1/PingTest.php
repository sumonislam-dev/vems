<?php

it('tells the app this is a VEMS server, without a login', function () {
    $this->getJson('/api/v1/ping')
        ->assertOk()
        ->assertExactJson(['app' => 'vems', 'api' => 'v1']);
});
