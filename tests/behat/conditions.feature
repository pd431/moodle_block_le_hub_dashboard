@block @block_le_hub_dashboard @javascript
Feature: A hub view is built from nested conditions that can be named, checked, exported and imported
  In order to say exactly which modules and assessments a view holds, and to remember why
  As education support (hub) staff
  I need conditions I can nest, name and check, with year as a condition, and a way to move views between people

  Background:
    Given the hub fixtures from hub-view.feature exist
    And the academic year "2025/26" starts on "2025-09-01"
    And the academic year "2026/27" starts on "2026-09-01"
    And "hub1" picked the hub categories "Faculty of Science, Faculty of Arts"
    And the course category "2025/6" exists under "Biosciences"
    And the course category "2026/7" exists under "Biosciences"
    And the module "BIO1001-2526" in the category "2025/6" has a summative "assign" "Lab report A" due "2026-11-20"
    And the module "BIO1001-2627" in the category "2026/7" has a summative "assign" "Lab report B" due "2026-12-20"
    And a summative "assign" "Sheet 1" in "MTH1001" was due "3 days ago"
    And a summative "assign" "Essay" in "HIS1" was due "3 days ago"

  # The tree (N1, N2).

  Scenario: A new view starts empty and shows nothing until it has a line
    When I log in as "hub1" and view the "Hub dashboard"
    And I create a hub view "Empty"
    And I open the view editor
    Then the view editor should say "0 of 8 modules"
    And the view editor should read "Nothing yet: add a condition to show modules."
    And I should not see "None ticked means every department" in the "Hub dashboard" block

  Scenario: Lines in an "any" set add to each other
    Given "hub1" has the hub view "Mixed" with the conditions:
      | any |                              |
      |     | must Department Biosciences  |
      |     | must Code starts with HIS    |
    When I log in as "hub1" and view the "Hub dashboard"
    Then there should be a hub row "Lab report A"
    And there should be a hub row "Essay"
    And there should be a hub row "Sheet 1"

  Scenario: Lines in an "all" set narrow each other, and "must not" takes away
    Given "hub1" has the hub view "Narrow" with the conditions:
      | all |                                  |
      |     | must Department Biosciences      |
      |     | must Code contains 1001          |
      |     | must not Code contains 2526      |
    When I log in as "hub1" and view the "Hub dashboard"
    Then there should be a hub row "Lab report B"
    And there should be a hub row "Sheet 1"
    And there should not be a hub row "Lab report A"
    And there should not be a hub row "Essay"

  Scenario: A set inside a set is worked out first
    Given "hub1" has the hub view "Nested" with the conditions:
      | any |                         |                              |
      |     | all                     |                              |
      |     |                         | must Department Biosciences  |
      |     |                         | must not Code contains 2627  |
      |     | must Single module HIS1 |                              |
    When I log in as "hub1" and view the "Hub dashboard"
    Then there should be a hub row "Lab report A"
    And there should be a hub row "Essay"
    And there should not be a hub row "Lab report B"

  Scenario: The editor builds a nested view and the list behind follows
    When I log in as "hub1" and view the "Hub dashboard"
    And I create a hub view "Built by hand"
    And I open the view editor
    And I add the condition "Department" "Physics" to the set "A module"
    And I add a restriction set to the set "A module"
    And I add the condition "Code starts with" "HIS" to the set "Restriction set"
    Then the view editor should read "Modules in Physics or code starts HIS."
    And the view editor should say "2 of 8 modules"
    And there should be a hub row "Essay"
    When I set the set "A module" to "all"
    Then the view editor should say "0 of 8 modules"
    And the view editor should read "Modules in Physics and code starts HIS."

  Scenario: A line can be turned round, and a line taken away
    Given "hub1" has the hub view "Narrow" with the conditions:
      | all |                              |
      |     | must Department Biosciences  |
      |     | must Code contains 2526      |
    When I log in as "hub1" and view the "Hub dashboard"
    And I open the view editor
    And I set the line "Code contains 2526" to "must not"
    Then the view editor should read "Modules in Biosciences and not code contains 2526."
    And there should not be a hub row "Lab report A"
    And there should be a hub row "Lab report B"
    When I click on "Remove Code contains 2526" "button" in the "Hub dashboard" "block"
    Then the view editor should read "Modules in Biosciences."
    And there should be a hub row "Lab report A"

  Scenario: A view cannot go past four levels of sets
    Given "hub1" has the hub view "Deep" with four levels of sets
    When I log in as "hub1" and view the "Hub dashboard"
    And I open the view editor
    Then the innermost set should not offer "Restriction set"

  Scenario: A view never reaches outside the hub's categories, whatever its logic
    Given the hub's valid categories are "Faculty of Science"
    And "hub1" has the hub view "Not science" with the conditions:
      | all |                                        |
      |     | must not Department Faculty of Science |
    When I log in as "hub1" and view the "Hub dashboard"
    Then there should not be a hub row "Essay"
    And there should not be a hub row "Lab report A"

  Scenario: The department picker keeps its indent at any depth
    Given the course category "Level 8" exists 8 levels under "Faculty of Science"
    When I log in as "hub1" and view the "Hub dashboard"
    And I create a hub view "Deep tree"
    And I open the view editor
    And I open the department picker in the set "A module"
    Then "Level 8" should be indented further than its parent in the department picker
    When I close the department picker with "Cancel"
    Then the view editor should read "Nothing yet: add a condition to show modules."

  # Year as a condition (N3, N4, N5).

  Scenario: Year (by category) follows the folder a module sits in, not its dates
    Given "hub1" has the hub view "Folder 2025/6" with the conditions:
      | all |                                  |
      |     | must Department Biosciences      |
      |     | must Year (by category) 2025/26  |
    When I log in as "hub1" and view the "Hub dashboard" with the year "All years"
    Then there should be a hub row "Lab report A"
    And there should not be a hub row "Lab report B"
    And there should not be a hub row "Sheet 1"

  Scenario: Year (by dates) follows the year picker's rule, assessment by assessment
    Given the module "BIO1001-2526" has no start or end date
    And the module "BIO1001-2526" in the category "2025/6" has a summative "assign" "Resit report" due "2027-10-01"
    And "hub1" has the hub view "This year by dates" with the conditions:
      | all |                                      |
      |     | must Department Biosciences          |
      |     | must Year (by dates) Current year    |
    When I log in as "hub1" and view the "Hub dashboard" with the year "All years"
    Then there should be a hub row "Lab report A"
    And there should not be a hub row "Resit report"

  Scenario: The two year conditions can disagree, and a module can match both
    Given the module "BIO1001-2526" runs from "2026-09-28" to "2027-06-01"
    And "hub1" has the hub view "Old folder, still running" with the conditions:
      | all |                                        |
      |     | must Year (by category) 2025/26        |
      |     | must Year (by dates) Current year      |
    When I log in as "hub1" and view the "Hub dashboard" with the year "All years"
    Then there should be a hub row "Lab report A"
    And there should not be a hub row "Lab report B"

  Scenario: "Current year" moves on by itself
    Given "hub1" has the hub view "Rolling" with the conditions:
      | all |                                        |
      |     | must Year (by category) Current year   |
    And the current academic year becomes "2025/26"
    When I log in as "hub1" and view the "Hub dashboard" with the year "All years"
    Then there should be a hub row "Lab report A"
    And there should not be a hub row "Lab report B"
    When the current academic year becomes "2026/27"
    And I log in as "hub1" and view the "Hub dashboard" with the year "All years"
    Then there should be a hub row "Lab report B"
    And there should not be a hub row "Lab report A"

  Scenario: The editor offers both year conditions and says the year picker still applies
    When I log in as "hub1" and view the "Hub dashboard"
    And I create a hub view "By year"
    And I open the view editor
    Then I should not see "The year picker still applies" in the "Hub dashboard" block
    When I add the condition "Year (by category)" "2025/26" to the set "A module"
    Then I should see "The year picker still applies" in the "Hub dashboard" block
    And the view editor should read "Modules in the 2025/26 folder."
    And the line "Year (by category) 2025/26" should say "1 match"
    When I add the condition "Year (by dates)" "Current year, 2025/26" to the set "A module"
    Then the view editor should read "Modules in the 2025/26 folder or with dates in Current year (2026/27) or 2025/26."

  # Names (N6).

  Scenario: A named line shows its name, and the logic stays one click away
    Given "hub1" has the hub view "Mixed" with the conditions:
      | any |                              |
      |     | must Department Biosciences  |
      |     | must Code starts with HIS    |
    When I log in as "hub1" and view the "Hub dashboard"
    And I open the view editor
    And I name the line "Code starts with HIS" "History cover"
    Then the view editor should read "Modules in Biosciences or “History cover”."
    When I click on "Show the full logic" "button" in the "Hub dashboard" "block"
    Then the view editor should read "Modules in Biosciences or code starts HIS."
    And there should be a hub row "Essay"

  Scenario: Clearing a name brings the line's own wording back
    Given "hub1" has the hub view "Mixed" with the line "Code starts with HIS" named "History cover"
    When I log in as "hub1" and view the "Hub dashboard"
    And I open the view editor
    And I name the line "History cover" ""
    Then the view editor should read "Modules in Biosciences or code starts HIS."

  Scenario: A set can be named too
    Given "hub1" has the hub view "Nested" with the conditions:
      | any |                         |                              |
      |     | all                     |                              |
      |     |                         | must Department Biosciences  |
      |     |                         | must not Code contains 2627  |
      |     | must Single module HIS1 |                              |
    When I log in as "hub1" and view the "Hub dashboard"
    And I open the view editor
    And I name the set "Restriction set" "Biology, not this year's"
    Then the view editor should read "Modules “Biology, not this year's” or is HIS1."

  # Counts and samples (N7).

  Scenario: Each line says how many modules it matches on its own, and shows a sample
    Given "hub1" has the hub view "Mixed" with the conditions:
      | any |                                |
      |     | must Department Biosciences    |
      |     | must Code starts with ZZZ      |
    When I log in as "hub1" and view the "Hub dashboard"
    And I open the view editor
    Then the line "Department Biosciences" should say "6 match"
    And the line "Code starts with ZZZ" should say "0 match"
    When I open the sample of the line "Department Biosciences"
    Then the sample should list "BIO1, BIO1001-2526, BIO1001-2627, MTH1001, MTH2003, MTH3005"

  Scenario: The sample opens from the keyboard and closes on Escape without closing the editor
    Given "hub1" has the hub view "Mixed" with the conditions:
      | any |                              |
      |     | must Department Biosciences  |
    When I log in as "hub1" and view the "Hub dashboard"
    And I open the view editor
    And I focus the count of the line "Department Biosciences"
    Then the sample should list "BIO1, BIO1001-2526, BIO1001-2627, MTH1001, MTH2003, MTH3005"
    When I press Escape in the view editor
    Then the sample should be closed
    And I should see "Department" in the "Hub dashboard" block
    When I press Escape in the view editor
    Then the view editor should be closed

  # Export and import (N8).

  Scenario: A view exported and imported again holds the same assessments and names
    Given "hub1" has the hub view "Mixed" with the line "Code starts with HIS" named "History cover"
    When I log in as "hub1" and view the "Hub dashboard"
    And I export the hub view "Mixed"
    And I import the hub view file exported from "Mixed"
    Then the import report should say "comes in as a new view"
    And the hub view "Mixed (2)" should be open
    And there should be a hub row "Essay"
    And I should see "History cover" in the "Hub dashboard" block

  Scenario: Export all my views holds every view of mine and nobody else's
    Given "hub1" has the hub views "Arts team" and "Everything", and last used "Arts team"
    And "hubhist" has the hub view "Private" with module codes starting with "MTH" or ""
    When I log in as "hub1" and view the "Hub dashboard"
    And I export all my hub views
    Then the export should hold the views "Arts team, Everything, Science team"

  Scenario: A department the file names by ID number is found even when it has moved
    Given the category "Biosciences" has the ID number "BIO"
    When I log in as "hub1" and view the "Hub dashboard"
    And I import the hub view file "department-by-idnumber-wrong-path.json"
    Then the import report should say "Biosciences: found by its ID number"
    And the hub view "Moved department" should be open
    And there should be a hub row "Lab report A"

  Scenario: A department the site does not have comes in marked, and matches nothing
    When I log in as "hub1" and view the "Hub dashboard"
    And I import the hub view file "department-unknown.json"
    Then the import report should say "Centre for Sport: not found"
    And I should see "Not found: Centre for Sport" in the "Hub dashboard" block
    And the line "Not found: Centre for Sport" should say "0 match"

  Scenario: A file that is not a hub view is refused and nothing is saved
    When I log in as "hub1" and view the "Hub dashboard"
    And I import the hub view file "not-a-view.json"
    Then the import report should say "This file is not a Hub dashboard view"
    And I should not see "New view (2)" in the "Hub dashboard" block
    And the hub view "Science team" should be open

  # Unchanged behaviour that must still hold.

  Scenario: Ignoring from a row still works on a view built from conditions
    Given "hub1" has the hub view "Mixed" with the conditions:
      | any |                              |
      |     | must Department Biosciences  |
    When I log in as "hub1" and view the "Hub dashboard"
    And I expand the row "Lab report A"
    And I click on "Ignore in Mixed" "button" in the "Hub dashboard" "block"
    And I click on "This assessment only" "link" in the "Hub dashboard" "block"
    And I click on "Click again to confirm" "link" in the "Hub dashboard" "block"
    Then there should not be a hub row "Lab report A"
    When I open the view editor
    Then I should see "Lab report A" in the view editor under "Exceptions"

  Scenario: Copying a view copies its conditions, names and exceptions
    Given "hub1" has the hub view "Mixed" with the line "Code starts with HIS" named "History cover"
    When I log in as "hub1" and view the "Hub dashboard"
    And I copy the hub view "Mixed" as "Mixed too"
    Then the hub view "Mixed too" should be open
    And there should be a hub row "Essay"
    When I open the view editor
    Then the view editor should read "Modules in Biosciences or “History cover”."
