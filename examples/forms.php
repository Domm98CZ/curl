<?php declare(strict_types=1);

// An urlencoded form and a multipart upload. getRequest() shows what send() would put on the wire, so
// this script prints both requests instead of posting them; replace getRequest() with send() to submit.
// Run: php examples/forms.php

require __DIR__ . '/../vendor/autoload.php';

use Domm98CZ\Curl\Fields;
use Domm98CZ\Curl\MultipartPart;
use Domm98CZ\Curl\RequestBuilder;

$form = RequestBuilder::post('https://api.example.com/search')
    ->withFormFields(
        Fields::create()
            ->with('query', 'price & stock')
            ->withAdded('tag', 'new')
            ->withAdded('tag', 'sale')
            ->with('exact', true)
    )
    ->getRequest();

printf("%s\n%s\n\n", $form->getHeaderLine('Content-Type'), $form->getBody());

$upload = RequestBuilder::post('https://api.example.com/upload')
    ->withMultipart(
        MultipartPart::field('title', 'Report'),
        MultipartPart::file('file', "id,name\n1,Ada\n", 'report.csv')->withContentType('text/csv'),
    )
    ->getRequest();

// the boundary is random, a fixed one keeps the output comparable
$boundary = explode('boundary=', $upload->getHeaderLine('Content-Type'))[1];
echo str_replace([$boundary, "\r\n"], ['BOUNDARY', "\n"], $upload->getHeaderLine('Content-Type') . "\n" . $upload->getBody());
