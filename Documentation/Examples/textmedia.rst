.. Diese Datei wird von "typo3 docshots:rst" erzeugt. Nicht bearbeiten – Texte bitte im Registry-YAML ergänzen.

.. _docshots-textmedia:

============
Text & Media
============

Text mit Bildern oder Videos.

.. contents::
   :local:
   :depth: 1

Einstellungen
=============

.. list-table::
   :header-rows: 1
   :widths: 25 15 15 35 10

   *  - Feld
      - Reiter
      - Standardwert
      - Mögliche Werte
      - Als Variante gezeigt
   *  - Position and alignment
      - Media
      - Above, center
      - Above, center; In text, right; In text, left
      - ja
   *  - Number of columns
      - Media
      - 2
      - 1; 2; 3
      - ja
   *  - Layout
      - Appearance
      - Default
      - Default; Layout 1
      - ja
   *  - Frame
      - Appearance
      - Default
      - Default; No frame
      - ja

Varianten
=========

.. _docshots-textmedia__default:

Standard
--------

Alle Einstellungen stehen auf dem Standardwert.

.. figure:: /Images/Docshots/textmedia/default.frontend.png
   :alt: Standard – Frontend
   :class: with-border with-shadow

   Frontend

.. figure:: /Images/Docshots/textmedia/default.backend.0.png
   :alt: Standard – Backend – Reiter „General“
   :class: with-border with-shadow

   Backend – Reiter „General“

.. figure:: /Images/Docshots/textmedia/default.backend.1.png
   :alt: Standard – Backend – Reiter „Media“
   :class: with-border with-shadow

   Backend – Reiter „Media“

.. figure:: /Images/Docshots/textmedia/default.backend.2.png
   :alt: Standard – Backend – Reiter „Appearance“
   :class: with-border with-shadow

   Backend – Reiter „Appearance“

.. code-block:: gherkin
   :class: docshot

   Scenario: Text & Media – Standard
     Given I am logged in to the TYPO3 backend
     When I open the docshot element "textmedia__default" in the backend
     And I select the backend tab "General"
     Then I save a screenshot of the backend form as "textmedia/default.backend.0.png"
     And I select the backend tab "Media"
     Then I save a screenshot of the backend form as "textmedia/default.backend.1.png"
     And I select the backend tab "Appearance"
     Then I save a screenshot of the backend form as "textmedia/default.backend.2.png"
     When I open the docshot element "textmedia__default" in the frontend
     Then I save a screenshot of the docshot element as "textmedia/default.frontend.png"

.. _docshots-textmedia__imageorient-25:

Bild rechts im Text
-------------------

Der Text umfließt das Bild.

*  **Position and alignment:** In text, right

.. figure:: /Images/Docshots/textmedia/imageorient-25.frontend.png
   :alt: Bild rechts im Text – Frontend
   :class: with-border with-shadow

   Frontend

.. figure:: /Images/Docshots/textmedia/imageorient-25.backend.1.png
   :alt: Bild rechts im Text – Backend – Reiter „Media“
   :class: with-border with-shadow

   Backend – Reiter „Media“

.. code-block:: gherkin
   :class: docshot

   Scenario: Text & Media – Bild rechts im Text
     Given I am logged in to the TYPO3 backend
     When I open the docshot element "textmedia__imageorient-25" in the backend
     And I select the backend tab "Media"
     Then I save a screenshot of the backend form as "textmedia/imageorient-25.backend.1.png"
     When I open the docshot element "textmedia__imageorient-25" in the frontend
     Then I save a screenshot of the docshot element as "textmedia/imageorient-25.frontend.png"

.. _docshots-textmedia__imageorient-26:

Position and alignment: In text, left
-------------------------------------

*  **Position and alignment:** In text, left

.. figure:: /Images/Docshots/textmedia/imageorient-26.frontend.png
   :alt: Position and alignment: In text, left – Frontend
   :class: with-border with-shadow

   Frontend

.. figure:: /Images/Docshots/textmedia/imageorient-26.backend.1.png
   :alt: Position and alignment: In text, left – Backend – Reiter „Media“
   :class: with-border with-shadow

   Backend – Reiter „Media“

.. code-block:: gherkin
   :class: docshot

   Scenario: Text & Media – Position and alignment: In text, left
     Given I am logged in to the TYPO3 backend
     When I open the docshot element "textmedia__imageorient-26" in the backend
     And I select the backend tab "Media"
     Then I save a screenshot of the backend form as "textmedia/imageorient-26.backend.1.png"
     When I open the docshot element "textmedia__imageorient-26" in the frontend
     Then I save a screenshot of the docshot element as "textmedia/imageorient-26.frontend.png"

.. _docshots-textmedia__imagecols-1:

Number of columns: 1
--------------------

*  **Number of columns:** 1

.. figure:: /Images/Docshots/textmedia/imagecols-1.frontend.png
   :alt: Number of columns: 1 – Frontend
   :class: with-border with-shadow

   Frontend

.. figure:: /Images/Docshots/textmedia/imagecols-1.backend.1.png
   :alt: Number of columns: 1 – Backend – Reiter „Media“
   :class: with-border with-shadow

   Backend – Reiter „Media“

.. code-block:: gherkin
   :class: docshot

   Scenario: Text & Media – Number of columns: 1
     Given I am logged in to the TYPO3 backend
     When I open the docshot element "textmedia__imagecols-1" in the backend
     And I select the backend tab "Media"
     Then I save a screenshot of the backend form as "textmedia/imagecols-1.backend.1.png"
     When I open the docshot element "textmedia__imagecols-1" in the frontend
     Then I save a screenshot of the docshot element as "textmedia/imagecols-1.frontend.png"

.. _docshots-textmedia__imagecols-3:

Number of columns: 3
--------------------

*  **Number of columns:** 3

.. figure:: /Images/Docshots/textmedia/imagecols-3.frontend.png
   :alt: Number of columns: 3 – Frontend
   :class: with-border with-shadow

   Frontend

.. figure:: /Images/Docshots/textmedia/imagecols-3.backend.1.png
   :alt: Number of columns: 3 – Backend – Reiter „Media“
   :class: with-border with-shadow

   Backend – Reiter „Media“

.. code-block:: gherkin
   :class: docshot

   Scenario: Text & Media – Number of columns: 3
     Given I am logged in to the TYPO3 backend
     When I open the docshot element "textmedia__imagecols-3" in the backend
     And I select the backend tab "Media"
     Then I save a screenshot of the backend form as "textmedia/imagecols-3.backend.1.png"
     When I open the docshot element "textmedia__imagecols-3" in the frontend
     Then I save a screenshot of the docshot element as "textmedia/imagecols-3.frontend.png"

.. _docshots-textmedia__layout-1:

Layout: Layout 1
----------------

*  **Layout:** Layout 1

.. figure:: /Images/Docshots/textmedia/layout-1.frontend.png
   :alt: Layout: Layout 1 – Frontend
   :class: with-border with-shadow

   Frontend

.. figure:: /Images/Docshots/textmedia/layout-1.backend.2.png
   :alt: Layout: Layout 1 – Backend – Reiter „Appearance“
   :class: with-border with-shadow

   Backend – Reiter „Appearance“

.. code-block:: gherkin
   :class: docshot

   Scenario: Text & Media – Layout: Layout 1
     Given I am logged in to the TYPO3 backend
     When I open the docshot element "textmedia__layout-1" in the backend
     And I select the backend tab "Appearance"
     Then I save a screenshot of the backend form as "textmedia/layout-1.backend.2.png"
     When I open the docshot element "textmedia__layout-1" in the frontend
     Then I save a screenshot of the docshot element as "textmedia/layout-1.frontend.png"

.. _docshots-textmedia__frame_class-none:

Frame: No frame
---------------

*  **Frame:** No frame

.. figure:: /Images/Docshots/textmedia/frame_class-none.frontend.png
   :alt: Frame: No frame – Frontend
   :class: with-border with-shadow

   Frontend

.. figure:: /Images/Docshots/textmedia/frame_class-none.backend.2.png
   :alt: Frame: No frame – Backend – Reiter „Appearance“
   :class: with-border with-shadow

   Backend – Reiter „Appearance“

.. code-block:: gherkin
   :class: docshot

   Scenario: Text & Media – Frame: No frame
     Given I am logged in to the TYPO3 backend
     When I open the docshot element "textmedia__frame_class-none" in the backend
     And I select the backend tab "Appearance"
     Then I save a screenshot of the backend form as "textmedia/frame_class-none.backend.2.png"
     When I open the docshot element "textmedia__frame_class-none" in the frontend
     Then I save a screenshot of the docshot element as "textmedia/frame_class-none.frontend.png"
