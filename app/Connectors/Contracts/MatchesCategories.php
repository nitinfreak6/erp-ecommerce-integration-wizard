<?php

namespace App\Connectors\Contracts;

/**
 * A target with its own fixed list of product categories. The visitor's matches arrive in the mapping as
 * ['categories' => [source group key => ['id' => ..., 'name' => ...]]].
 */
interface MatchesCategories
{
    /**
     * The top level of the list: what a dropdown shows before anything is typed.
     *
     * @return list<array{id:string,name:string}>
     */
    public function mainCategories(): array;

    /**
     * Categories whose name fits the words, best first.
     *
     * @return list<array{id:string,name:string}> name is the full path, since many categories share a last name
     */
    public function searchCategories(string $words): array;

    /**
     * The full names of these categories. An id the target does not know is left out.
     *
     * @param  list<string>  $ids
     * @return array<string,string> id => full name
     */
    public function categoryNames(array $ids): array;
}
