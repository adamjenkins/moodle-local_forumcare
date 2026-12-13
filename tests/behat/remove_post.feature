@local @local_forumcare
Feature: Remove a reported post, and undo the removal
  In order to take offensive content down once I have decided, and change my mind if needed
  As a teacher
  I need to remove a reported post so that nobody can read it or see who wrote it, and restore it

  Background:
    Given the following "courses" exist:
      | fullname | shortname | summary |
      | Course 1 | C1        |         |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher1 | Terry     | Teacher  |
      | student1 | Sam       | Student  |
      | student2 | Jordan    | Blake    |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
      | student2 | C1     | student        |
    And the following "activities" exist:
      | activity | name       | course | idnumber |
      | forum    | Care forum | C1     | forum1   |
    And the following "local_forumcare > forums" exist:
      | forum  |
      | forum1 |
    And the following "local_forumcare > reasons" exist:
      | name               |
      | Offensive language |
    And the following "mod_forum > discussions" exist:
      | user     | forum  | name   | message                            |
      | teacher1 | forum1 | Week 1 | What did you think of the reading? |
    And the following "mod_forum > posts" exist:
      | user     | parentsubject | subject     | message                   |
      | student1 | Week 1        | Rude reply  | Everyone here is useless. |
      | student2 | Rude reply    | Calm answer | That is not a kind thing. |
      | student1 | Week 1        | Spam reply  | Buy cheap watches now.    |
    And the following "local_forumcare > reports" exist:
      | post       | reporter | reason             |
      | Rude reply | student2 | Offensive language |
      | Spam reply | student2 | Offensive language |

  @javascript
  Scenario: A removed post with a reply leaves a placeholder, one without replies goes, and undoing brings it back
    Given I am on the "C1" "local_forumcare > Review queue" page logged in as teacher1
    When I click on "Remove post" "link" in the "Rude reply" "table_row"
    And I click on "Remove post" "button" in the ".modal.show" "css_element"
    Then I should see "Reviewed (Removed)" in the "table.generaltable" "css_element"
    And I should see "Decision: Removed" in the "table.generaltable" "css_element"
    And I should see "Undo this judgment" in the "table.generaltable" "css_element"
    And I should see "Removed by a moderator" in the "table.generaltable" "css_element"
    And I click on "Remove post" "link" in the "Spam reply" "table_row"
    And I click on "Remove post" "button" in the ".modal.show" "css_element"
    And I should not see "Remove post" in the "table.generaltable" "css_element"
    And I should not see "Mark as OK" in the "table.generaltable" "css_element"
    And I am on the "Care forum" "forum activity" page logged in as student2
    And I follow "Week 1"
    And I should see "Removed by a moderator"
    And I should see "That is not a kind thing."
    And I should not see "Everyone here is useless."
    And I should not see "Buy cheap watches now."
    And I should not see "Sam Student"
    And I am on the "C1" "local_forumcare > Review queue" page logged in as teacher1
    And I click on "Undo this judgment" "link" in the "Everyone here is useless." "table_row"
    And I should see "Mark as OK" in the "Rude reply" "table_row"
    And I am on the "Care forum" "forum activity" page logged in as student2
    And I follow "Week 1"
    And I should see "Everyone here is useless."
    And I should see "Sam Student"
    And I should not see "Buy cheap watches now."

  Scenario: Show all reports by a reporter or about a person
    Given I am on the "C1" "local_forumcare > Review queue" page logged in as teacher1
    When I click on "Show all reports about this person" "link" in the "Spam reply" "table_row"
    Then I should see "Spam reply" in the "table.generaltable" "css_element"
    And I should see "Rude reply" in the "table.generaltable" "css_element"
    And I click on "Show all reports by this reporter" "link" in the "Spam reply" "table_row"
    And I should see "Rude reply" in the "table.generaltable" "css_element"

  @javascript
  Scenario: A decision in a grouped review queue leaves the group open
    Given I am on the "C1" "local_forumcare > Review queue" page logged in as teacher1
    And I set the field "Group by" to "Reportee"
    And I press "Apply filter"
    And I click on "details.local-forumcare-group summary" "css_element"
    When I click on "Mark as OK" "link" in the "Rude reply" "table_row"
    Then "Undo this judgment" "link" should exist in the "Rude reply" "table_row"
    And "details.local-forumcare-group[open]" "css_element" should exist
    And "Mark as OK" "link" should exist in the "Spam reply" "table_row"
