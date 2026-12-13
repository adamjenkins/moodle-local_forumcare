@local @local_forumcare
Feature: Flag repeated short replies and group the review queue
  In order to spot students who keep replying with a word or two, and to see who reports whom
  As a teacher
  I need short-reply flags in the review queue and a "Group by" control that remembers my choice

  # Each reply gets its own subject: the reply form keeps the parent's subject, and the core
  # reply step finds the parent post by subject.
  Background:
    Given the following "courses" exist:
      | fullname | shortname | summary |
      | Course 1 | C1        |         |
    And the following "users" exist:
      | username | firstname | lastname |
      | teacher1 | Terry     | Teacher  |
      | student1 | Sam       | Student  |
      | student2 | Jordan    | Blake    |
      | student3 | Alex      | Third    |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
      | student1 | C1     | student        |
      | student2 | C1     | student        |
      | student3 | C1     | student        |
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
      | user     | forum  | name   | message                             |
      | teacher1 | forum1 | Week 1 | What did you think of the reading? |

  Scenario: Three short replies raise a flag listing the replies
    Given I am on the "Care forum" "forum activity" page logged in as student1
    When I reply "Week 1" post from "Care forum" forum with:
      | Subject | Reply 1 |
      | Message | Yes |
    And I reply "Week 1" post from "Care forum" forum with:
      | Subject | Reply 2 |
      | Message | I agree |
    And I reply "Week 1" post from "Care forum" forum with:
      | Subject | Reply 3 |
      | Message | 👍 |
    And I am on the "C1" "local_forumcare > Review queue" page logged in as teacher1
    Then I should see "Repeated short replies" in the "table.generaltable" "css_element"
    And I should see "3 short replies" in the "table.generaltable" "css_element"
    And I should see "I agree" in the ".local-forumcare-flagposts" "css_element"
    And "Mark as OK" "link" should exist in the "table.generaltable" "css_element"
    And "Hide posts" "link" should exist in the "table.generaltable" "css_element"
    And "Suspend user in this course" "link" should exist in the "table.generaltable" "css_element"
    And "Remove posts" "link" should exist in the "table.generaltable" "css_element"
    And I set the field "Group by" to "Reporter"
    And I press "Apply filter"
    And I should see "Automatic: short replies" in the "details.local-forumcare-group summary" "css_element"
    And I should see "1 report" in the "details.local-forumcare-group summary" "css_element"

  @javascript
  Scenario: A flag's short replies are removed together and put back by undoing
    Given I am on the "Care forum" "forum activity" page logged in as student1
    When I reply "Week 1" post from "Care forum" forum with:
      | Subject | Reply 1 |
      | Message | Yes |
    And I reply "Week 1" post from "Care forum" forum with:
      | Subject | Reply 2 |
      | Message | I agree |
    And I reply "Week 1" post from "Care forum" forum with:
      | Subject | Reply 3 |
      | Message | Sure |
    And I am on the "C1" "local_forumcare > Review queue" page logged in as teacher1
    And I click on "Remove posts" "link" in the "table.generaltable" "css_element"
    And I click on "Remove posts" "button" in the "Remove these posts?" "dialogue"
    Then I should see "Decision: Removed" in the "table.generaltable" "css_element"
    And I should see "Removed by a moderator" in the ".local-forumcare-flagposts" "css_element"
    And I should see "I agree" in the ".local-forumcare-flagposts" "css_element"
    And I am on the "Care forum" "forum activity" page logged in as student1
    And I follow "Week 1"
    And I should not see "I agree"
    And I am on the "C1" "local_forumcare > Review queue" page logged in as teacher1
    And I click on "Undo this judgment" "link" in the "table.generaltable" "css_element"
    And "Remove posts" "link" should exist in the "table.generaltable" "css_element"
    And I should not see "Removed by a moderator" in the ".local-forumcare-flagposts" "css_element"
    And I am on the "Care forum" "forum activity" page logged in as student1
    And I follow "Week 1"
    And I should see "I agree"

  Scenario: Two short replies raise no flag
    Given I am on the "Care forum" "forum activity" page logged in as student1
    When I reply "Week 1" post from "Care forum" forum with:
      | Subject | Reply 4 |
      | Message | Yes |
    And I reply "Week 1" post from "Care forum" forum with:
      | Subject | Reply 5 |
      | Message | OK |
    And I am on the "C1" "local_forumcare > Review queue" page logged in as teacher1
    # The queue is empty: no table at all, only the empty-queue notice.
    Then I should see "Nothing to display"
    And ".local-forumcare-flagposts" "css_element" should not exist

  Scenario: An administrator lowers the thresholds so two short replies raise a flag
    Given I log in as "admin"
    And I navigate to "Plugins > Local plugins > Forum care" in site administration
    And I set the field "id_s_local_forumcare_shortreply_count" to "2"
    And I set the field "id_s_local_forumcare_shortreply_words" to "4"
    And I press "Save changes"
    And I should see "Changes saved"
    And I log out
    And I am on the "Care forum" "forum activity" page logged in as student1
    When I reply "Week 1" post from "Care forum" forum with:
      | Subject | Reply 6 |
      | Message | Me too here |
    And I reply "Week 1" post from "Care forum" forum with:
      | Subject | Reply 7 |
      | Message | Same |
    And I am on the "C1" "local_forumcare > Review queue" page logged in as teacher1
    Then I should see "Repeated short replies" in the "table.generaltable" "css_element"
    And I should see "2 short replies" in the "table.generaltable" "css_element"

  Scenario: Short replies spread over two forums raise one flag
    Given the following "activities" exist:
      | activity | name         | course | idnumber |
      | forum    | Second forum | C1     | forum2   |
    And the following "local_forumcare > forums" exist:
      | forum  |
      | forum2 |
    And the following "mod_forum > discussions" exist:
      | user     | forum  | name   | message                    |
      | teacher1 | forum2 | Week 2 | Any questions about week 2? |
    And I am on the "Care forum" "forum activity" page logged in as student1
    When I reply "Week 1" post from "Care forum" forum with:
      | Subject | Reply 8 |
      | Message | Yes |
    And I reply "Week 2" post from "Second forum" forum with:
      | Subject | Reply 9 |
      | Message | No |
    And I reply "Week 2" post from "Second forum" forum with:
      | Subject | Reply 10 |
      | Message | OK thanks |
    And I am on the "C1" "local_forumcare > Review queue" page logged in as teacher1
    Then I should see "3 short replies" in the "table.generaltable" "css_element"
    And I should see "OK thanks" in the ".local-forumcare-flagposts" "css_element"
    And I should see "Yes" in the ".local-forumcare-flagposts" "css_element"

  Scenario: A teacher changes the thresholds for their course only
    Given I am on the "C1" "local_forumcare > Course settings" page logged in as teacher1
    And the field "Short replies before a flag" matches value "3"
    When I set the field "Short replies before a flag" to "1"
    And I press "Save changes"
    Then I should see "Enter at least 2"
    And I set the field "Short replies before a flag" to "2"
    And I press "Save changes"
    And I should see "Forum care settings saved"
    And the field "Short replies before a flag" matches value "2"
    And I log out
    And I am on the "Care forum" "forum activity" page logged in as student1
    And I reply "Week 1" post from "Care forum" forum with:
      | Subject | Reply 11 |
      | Message | Yes |
    And I reply "Week 1" post from "Care forum" forum with:
      | Subject | Reply 12 |
      | Message | Same |
    And I am on the "C1" "local_forumcare > Review queue" page logged in as teacher1
    And I should see "2 short replies" in the "table.generaltable" "css_element"

  Scenario: Group reports by reporter and by reportee, and the choice is remembered
    Given the following "mod_forum > discussions" exist:
      | user     | forum  | name      | message                           |
      | student2 | forum1 | Rude post | Some people here are useless.     |
      | student3 | forum1 | Spam post | Buy cheap watches at my website. |
    And the following "local_forumcare > reports" exist:
      | post      | reporter | reason             |
      | Rude post | student1 | Offensive language |
      | Rude post | student3 | Offensive language |
      | Spam post | student1 | Offensive language |
    And I am on the "C1" "local_forumcare > Review queue" page logged in as teacher1
    And the field "Group by" matches value "None"
    When I set the field "Group by" to "Reporter"
    And I press "Apply filter"
    Then I should see "Sam Student" in the "details.local-forumcare-group:nth-of-type(1) summary" "css_element"
    And I should see "2 reports" in the "details.local-forumcare-group:nth-of-type(1) summary" "css_element"
    And I should see "Alex Third" in the "details.local-forumcare-group:nth-of-type(2) summary" "css_element"
    And I should see "1 report" in the "details.local-forumcare-group:nth-of-type(2) summary" "css_element"
    And I should see "Spam post" in the "details.local-forumcare-group:nth-of-type(1)" "css_element"
    And I should not see "Spam post" in the "details.local-forumcare-group:nth-of-type(2)" "css_element"
    When I set the field "Group by" to "Reportee"
    And I press "Apply filter"
    Then I should see "Jordan Blake" in the "details.local-forumcare-group:nth-of-type(1) summary" "css_element"
    And I should see "2 reports" in the "details.local-forumcare-group:nth-of-type(1) summary" "css_element"
    And I should see "Alex Third" in the "details.local-forumcare-group:nth-of-type(2) summary" "css_element"
    # The choice is a user preference: it survives leaving the page.
    And I am on "Course 1" course homepage
    And I am on the "C1" "local_forumcare > Review queue" page
    And the field "Group by" matches value "Reportee"
    And I should see "Jordan Blake" in the "details.local-forumcare-group:nth-of-type(1) summary" "css_element"
    When I set the field "Group by" to "None"
    And I press "Apply filter"
    Then "details.local-forumcare-group" "css_element" should not exist
    And I should see "Rude post" in the "table.generaltable" "css_element"
