import unittest

from regression import deprecation_locations


class DeprecationLocationsTest(unittest.TestCase):
    def test_only_origin_lines_are_reported(self):
        output = ("1 test triggered 1 deprecation:\n"
                  "1) /runner/project/config/filesystems.php:44\n"
                  "A deprecation message\nTriggered by:\n"
                  "* /runner/project/tests/Feature/ExampleTest.php:12\n")
        self.assertEqual(["config/filesystems.php:44"], deprecation_locations(output))

    def test_windows_paths_are_relative(self):
        self.assertEqual(["app/Service.php:10"], deprecation_locations("1) C:\\private\\app\\Service.php:10\n"))
