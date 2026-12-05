@cachestore @cachestore_memcachedshared
Feature: Keep Moodle's caches in shared Memcached servers
  In order to share caches between web servers without Redis
  As a site administrator
  I need to add a Memcached store, have it checked, and have Moodle use it

  Background:
    Given Memcached test servers are available

  Scenario: Add a store on working servers
    Given I log in as "admin"
    And I navigate to "Plugins > Caching > Configuration" in site administration
    And I click on "Add instance" "link" in the "Memcached (shared)" "table_row"
    And I set the field "Store name" to "Shared pool"
    And I set the field "Servers" to the Memcached test servers
    And I set the field "Key prefix" to "campus_"
    When I press "Save changes"
    Then I should see "Shared pool" in the "Shared pool" "table_row"
    And I should see "Memcached (shared)" in the "Shared pool" "table_row"

  Scenario: A server that does not answer is refused before saving
    Given I log in as "admin"
    And I navigate to "Plugins > Caching > Configuration" in site administration
    And I click on "Add instance" "link" in the "Memcached (shared)" "table_row"
    And I set the field "Store name" to "Typo"
    And I set the field "Servers" to "127.0.0.1:1"
    When I press "Save changes"
    Then I should see "None of these servers answered"

  Scenario: A server line that is not a server is refused
    Given I log in as "admin"
    And I navigate to "Plugins > Caching > Configuration" in site administration
    And I click on "Add instance" "link" in the "Memcached (shared)" "table_row"
    And I set the field "Store name" to "Bad line"
    And I set the field "Servers" to "cache1 cache2"
    When I press "Save changes"
    Then I should see "This line is not a server: cache1 cache2"

  Scenario: Course pages are built from course module information kept in the store
    Given the following config values are set as admin:
      | perfdebug | 15 |
    And the following "courses" exist:
      | fullname        | shortname |
      | Network Defence | NET101    |
    And the following "activities" exist:
      | activity | course | name                 |
      | page     | NET101 | Firewall basics      |
    And the "core/coursemodinfo" cache is kept in a Memcached (shared) store
    When I am on the "NET101" "Course" page logged in as "admin"
    Then I should see "Firewall basics"
    And "cachestore_memcachedshared" "table_row" should exist
    And I reload the page
    And I should see "Firewall basics"
