<?php

use Symfony\Component\Yaml\Yaml;

// Laravel Boost looks in this folder and skips a skill without a readable name or description, without a word.
it('ships the skill where Laravel Boost finds it, with a readable header', function (string $name) {
    $skill = file_get_contents(__DIR__."/../../resources/boost/skills/{$name}/SKILL.md");

    expect(preg_match('/^---\s*\n(.*?)\n---\s*\n/s', $skill, $match))->toBe(1);

    $header = Yaml::parse($match[1]);

    expect($header['name'])->toBe($name)
        ->and($header['description'])->toBeString()->not->toBeEmpty();
})->with(['panoro-analyse', 'panoro-markieren']);
