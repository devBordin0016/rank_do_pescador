<?php

test('the site root sends visitors to the login page', function () {
    $response = $this->get(route('home'));

    $response->assertRedirect('/login');
});
