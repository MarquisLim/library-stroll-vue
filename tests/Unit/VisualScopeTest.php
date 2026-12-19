<?php

namespace Tests\Unit;

use App\Services\Search\AssistantCanonicalEvidence;
use App\Services\Search\CollectionCriteria;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class VisualScopeTest extends TestCase
{
    public static function examples(): iterable
    {
        foreach ([
            'confirmed' => [
                'Горное озеро. В кадре ни одного человека.', 'Горное озеро. В кадре нет людей и машин.',
                'Mountain lake. No people and no cars.', 'Горное озеро. Нет людей и детей.', 'Озеро в горах. Во всём кадре нет людей.',
                'Mountain lake. No people. No swimmers.', 'Горное озеро. Людей нет. На берегу нет детей.','Горное озеро. Людей нет.', 'Горное озеро. Без людей.', 'A mountain lake. No people.',
                'A mountain lake. No people. No hikers.', 'A lake surrounded by mountains. No people.',
                'Озеро среди гор. В кадре нет людей.', 'Alpine lake without any people.',
                'A lake nestled between mountains. Nobody is visible.', 'Озеро в горах. Люди отсутствуют.'],
            'unknown' => [
                'Горное озеро. На переднем плане нет людей.', 'Горное озеро. На берегу нет детей.',
                'Mountain lake. No people and no cars on the shore.', 'Горное озеро. На пляже ни одного человека.','Mountain lake. At the pier there are no people.', 'Mountain lake. A boat without people.',
                'Горное озеро. В лодке людей нет.', 'Mountain lake. There is no evidence of people.',
                'A mountain lake.', 'A mountain lake. No people in the foreground.',
                'No people. A lake and a distant range of mountains.', 'Mountains. A lake. No people.',
                'Горное озеро. На берегу нет людей.', 'Вдали людей нет. Озеро в горах.',
                'A mountain lake. Not without people.', 'Озеро у подножия гор. Людей не…',
                'Mountain lake. No hikers.', 'Mountain lake. No people wearing glasses.',
                'Горное озеро. Не без людей.', 'No people. Possibly a mountain lake.',
                'Mountain lake. No people visible on shore.', 'Горное озеро. Людей нет на переднем плане.'],
            'contradicted' => [
                'Горное озеро. Людей нет. На берегу двое детей.', 'Горное озеро. Нет людей. На пляже девушка с собакой.',
                'Mountain lake. No people. Two swimmers are visible.', 'Озеро в горах. Без людей. У воды рыбак.',
                'Mountain lake. No people. A cyclist on the path.', 'Горное озеро. Нет людей. Двое детей на берегу.','Горное озеро. Люди на берегу.', 'Mountain lake. No people. A hiker.',
                'A mountain lake. No people in the foreground but a woman in the distance.',
                'Горное озеро. Людей нет. Дети в лодке.', 'A mountain lake. Two people without hats.'],
        ] as $state => $phrases) {
            foreach ($phrases as $phrase) {
                yield $phrase => [$phrase, $state];
            }
        }
    }

    #[DataProvider('examples')]
    public function test_scope(string $summary, string $state): void
    {
        $plan = CollectionCriteria::parse(['topic' => 'Собери 10 разных горных озёр без людей']);
        $units = AssistantCanonicalEvidence::units('f3', $summary, false);
        self::assertSame($state, CollectionCriteria::check($plan, $units)['state']);
    }
}
